<?php

namespace Modules\StratosCore\Services;

use App\Contracts\Service;
use App\Exceptions\PirepError;
use App\Models\Acars;
use App\Models\Enums\AcarsType;
use App\Models\Enums\PirepFieldSource;
use App\Models\Enums\PirepState;
use App\Models\Pirep;
use App\Models\PirepFare;
use App\Models\PirepField;
use App\Models\PirepFieldValue;
use App\Services\PirepService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Modules\StratosCore\Events\FlightCompleting;
use Modules\StratosCore\Events\LandingReportStored;
use Modules\StratosCore\Models\LandingReport;

/**
 * Files a flight Stratos has completed: keeps the landing report in the module's
 * table, then files the PIREP through phpVMS the way its own API does
 */
class FlightCompletion extends Service
{
    /**
     * Earth's mean radius in nautical miles
     */
    private const EARTH_RADIUS_NMI = 3440.065;

    public function __construct(
        private readonly SimBriefOfps $ofps,
        private readonly FlightLoads $loads,
        private readonly Diversions $diversions,
        private readonly PirepService $pireps
    ) {}

    /**
     * Store the landing report and file the PIREP. The module's data and phpVMS's file()
     * happen in one transaction, so a failure there leaves the PIREP in progress with
     * nothing kept, and Stratos can try again.
     *
     * submit() runs after the commit, as in phpVMS's own API. Its listeners (bid removal,
     * auto-accept, notifications, other modules) see the filed PIREP, and one that fails
     * is reported without undoing the filing. phpVMS handles a diversion there too.
     *
     * @param  array  $payload  The completion body Stratos sent
     *
     * @throws \Throwable
     */
    public function complete(Pirep $pirep, array $payload): Pirep
    {
        [$pirep, $report, $diversion] = DB::transaction(function () use ($pirep, $payload) {
            // A second request for the same flight waits here, then sees it filed
            $locked = Pirep::lockForUpdate()->find($pirep->id);
            if ($locked === null || ! in_array($locked->state, [PirepState::IN_PROGRESS, PirepState::PAUSED], true)) {
                throw new PirepError($pirep, 'PIREP has already been submitted');
            }

            $pirep = $locked;

            event(new FlightCompleting($pirep));

            $report = $this->storeReport($pirep, $payload);
            $this->storeLogs($pirep, $payload);

            // An OFP generated after the flight started is linked here, which releases its aircraft
            $ofp = $pirep->simbrief ?? ($pirep->flight ? $this->ofps->unusedFor($pirep->user, $pirep->flight) : null);
            $attrs = $this->pirepAttrs($pirep, $payload);
            if ($ofp !== null) {
                $attrs['simbrief_id'] = $ofp->id;
            }

            $fares = $ofp ? $this->ofps->faresFor($ofp) : [];

            // A flight started on 1.0.0 without an OFP has no load yet, so give it one now
            if ($fares === [] && $pirep->aircraft !== null && ! PirepFare::where('pirep_id', $pirep->id)->exists()) {
                $fares = $this->loads->generate($pirep->flight, $pirep->aircraft);
            }

            $diversion = $this->diversions->fields($pirep, $payload);
            $pirep = $this->pireps->file($pirep, $attrs, $this->submissionFields($payload, $diversion), $fares);

            return [$pirep, $report, $diversion];
        });

        Log::info('Stratos: PIREP filed, pirep_id: '.$pirep->id);

        // Without a SimBrief route, draw the filed route the way phpVMS's API does
        if (! Acars::where(['pirep_id' => $pirep->id, 'type' => AcarsType::ROUTE])->exists()) {
            try {
                $this->pireps->saveRoute($pirep);
            } catch (\Exception $e) {
                Log::warning('Stratos: could not save the route for PIREP '.$pirep->id.': '.$e->getMessage());
            }
        }

        // A diversion changes both while the PIREP is submitted
        $plannedArrival = $pirep->arr_airport_id;
        $flight = $pirep->flight;

        try {
            $this->pireps->submit($pirep);
        } catch (\Throwable $e) {
            Log::error('Stratos: PIREP '.$pirep->id.' is filed, but submitting it failed');
            report($e);
        }

        $pirep->refresh();

        if ($diversion !== []) {
            $this->diversions->finish($pirep, $plannedArrival, $flight);
        }

        if ($report !== null) {
            try {
                event(new LandingReportStored($pirep, $report));
            } catch (\Throwable $e) {
                Log::error('Stratos: a LandingReportStored listener failed for PIREP '.$pirep->id);
                report($e);
            }
        }

        return $pirep;
    }

    /**
     * The native PIREP columns. Stratos sends hours, fpm and lbs.
     */
    private function pirepAttrs(Pirep $pirep, array $payload): array
    {
        $attrs = [
            'distance' => $this->distanceFlown($payload['history'] ?? null)
                ?? (float) $pirep->getRawOriginal('planned_distance'),
        ];

        // The times Stratos recorded at blocks off and on win over the ones stamped from phase reports
        foreach (['block_off_time', 'block_on_time'] as $key) {
            $time = $this->utcTime($payload[$key] ?? null);
            if ($time !== null) {
                $attrs[$key] = $time;
            }
        }

        // Anything Stratos didn't send is left as it is
        if (is_numeric($payload['flight_time'] ?? null)) {
            $attrs['flight_time'] = (int) round($payload['flight_time'] * 60);
        }

        foreach (['landing_rate', 'fuel_used', 'block_fuel', 'zfw'] as $key) {
            if (is_numeric($payload[$key] ?? null)) {
                $attrs[$key] = (float) $payload[$key];
            }
        }

        return $attrs;
    }

    /**
     * An ISO 8601 time from Stratos in UTC, or null when it's missing or can't be read
     */
    private function utcTime(mixed $value): ?Carbon
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return Carbon::parse($value)->utc();
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * Great circle distance along the track, in nmi. Null when there's no track.
     */
    private function distanceFlown(mixed $history): ?float
    {
        if (! is_array($history)) {
            return null;
        }

        $distance = 0.0;
        $previous = null;
        foreach ($history as $point) {
            if (! is_numeric($point['latitude'] ?? null) || ! is_numeric($point['longitude'] ?? null)) {
                continue;
            }

            $current = [deg2rad((float) $point['latitude']), deg2rad((float) $point['longitude'])];
            if ($previous !== null) {
                $a = sin(($current[0] - $previous[0]) / 2) ** 2
                    + cos($previous[0]) * cos($current[0]) * sin(($current[1] - $previous[1]) / 2) ** 2;
                $distance += 2 * self::EARTH_RADIUS_NMI * asin(min(1.0, sqrt($a)));
            }

            $previous = $current;
        }

        return $previous === null || $distance === 0.0 ? null : round($distance, 2);
    }

    /**
     * The airline's fields from the nested additional_fields object, as PIREP field values.
     * One that matches a phpVMS PIREP field, by name and then by slug, takes its name;
     * any other keeps the key Stratos sent, unless the admin page's switch is off.
     * A diversion's fields are always stored, and win over an airline's field of the same name.
     *
     * @param  array<string, string>  $diversion  From Diversions::fields()
     * @return PirepFieldValue[]
     */
    private function submissionFields(array $payload, array $diversion): array
    {
        // Only the nested object counts; Console tells airlines the module ignores top level fields
        $submitted = is_array($payload['additional_fields'] ?? null) ? $payload['additional_fields'] : [];
        $storeAll = (string) kvp('stratos.store_all_fields', '1') !== '0';

        // Always written, below, so it isn't looked up as a submission field
        unset($submitted['simulator_version']);

        $fields = [
            new PirepFieldValue([
                'name' => 'simulator_version',
                'value' => $this->fieldValue($payload['simulator_version'] ?? null),
                'source' => PirepFieldSource::ACARS,
            ]),
        ];

        foreach ($diversion as $name => $value) {
            $fields[] = new PirepFieldValue([
                'name' => $name,
                'value' => $this->fieldValue($value),
                'source' => PirepFieldSource::ACARS,
            ]);
        }

        $reserved = array_map(str_slug(...), array_keys($diversion));
        $pirep_fields = PirepField::all();
        foreach ($submitted as $key => $value) {
            $key = (string) $key;
            if (in_array(str_slug($key), $reserved, true)) {
                continue;
            }

            $field = $pirep_fields->firstWhere('name', $key)
                ?? $pirep_fields->firstWhere('slug', str_slug($key));

            // The admin page's switch: off keeps only the fields the airline defined in phpVMS
            if ($field === null && ! $storeAll) {
                continue;
            }

            $fields[] = new PirepFieldValue([
                'name' => $field?->name ?? $key,
                'value' => $this->fieldValue($value),
                'source' => PirepFieldSource::ACARS,
            ]);
        }

        return $fields;
    }

    /**
     * The landing analyser's report, when Stratos sent one
     */
    private function storeReport(Pirep $pirep, array $payload): ?LandingReport
    {
        $landing = $payload['landing_report'] ?? null;
        if (! is_array($landing)) {
            return null;
        }

        $touchdown = is_array($landing['touchdown'] ?? null) ? $landing['touchdown'] : [];

        return LandingReport::updateOrCreate(['pirep_id' => $pirep->id], [
            'landing_rate' => is_numeric($payload['landing_rate'] ?? null) ? (int) round($payload['landing_rate']) : null,
            'touchdown_g' => $this->numberOrNull($touchdown, 'gForce'),
            'touchdown_lat' => $this->numberOrNull($touchdown, 'latitude'),
            'touchdown_lon' => $this->numberOrNull($touchdown, 'longitude'),
            'landing_score' => is_numeric($landing['compositeScore'] ?? null) ? (int) round($landing['compositeScore']) : null,
            'landing_grade' => is_string($landing['grade'] ?? null) ? mb_substr($landing['grade'], 0, 4) : null,
            'landing_report' => $landing,
        ]);
    }

    /**
     * The flight log and the pilot's comments, as ACARS log lines
     */
    private function storeLogs(Pirep $pirep, array $payload): void
    {
        $lines = array_merge(
            is_array($payload['flight_log'] ?? null) ? $payload['flight_log'] : [],
            is_array($payload['comments'] ?? null) ? $payload['comments'] : [],
        );

        foreach ($lines as $line) {
            if (! is_array($line) || ! is_scalar($line['event'] ?? null) || (string) $line['event'] === '') {
                continue;
            }

            Acars::create([
                'pirep_id' => $pirep->id,
                'type' => AcarsType::LOG,
                'log' => Str::limit((string) $line['event'], 250),
                'created_at' => $this->timestamp($line['timestamp'] ?? null),
            ]);
        }
    }

    private function timestamp(mixed $value): Carbon
    {
        if (is_string($value) && $value !== '') {
            try {
                return Carbon::parse($value)->setTimezone('UTC');
            } catch (\Exception) {
            }
        }

        return Carbon::now('UTC');
    }

    /**
     * pirep_field_values.value is a string column
     */
    private function fieldValue(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_bool($value) || is_array($value)) {
            $value = json_encode($value);
        }

        return mb_substr((string) $value, 0, 191);
    }

    private function numberOrNull(array $data, string $key): ?float
    {
        return is_numeric($data[$key] ?? null) ? (float) $data[$key] : null;
    }
}
