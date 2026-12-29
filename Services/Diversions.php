<?php

namespace Modules\StratosCore\Services;

use App\Contracts\Service;
use App\Exceptions\DuplicateFlight;
use App\Models\Enums\PirepStatus;
use App\Models\Flight;
use App\Models\Pirep;
use App\Services\AirportService;
use App\Services\FlightService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Hands a diverted flight to phpVMS's own diversion handling through the PIREP field it
 * looks for, then does what phpVMS leaves out: the Diverted status and, when the airline
 * wants it, a flight to take the aircraft on to where it was booked to go
 */
class Diversions extends Service
{
    /** Whether a diversion creates a repositioning flight. Missing means off. */
    public const REPOSITIONING_KEY = 'stratos.create_repositioning_flights';

    /** phpVMS looks for this field by its slug, diversion-airport */
    private const AIRPORT_FIELD = 'Diversion Airport';

    private const REASON_FIELD = 'Diversion Reason';

    /** A rough block time: taxi, climb and descent, then the distance at an airliner's average speed */
    private const FIXED_MINUTES = 30;

    private const AVERAGE_KNOTS = 420;

    public function __construct(
        private readonly FlightService $flights,
        private readonly AirportService $airports
    ) {}

    /**
     * The PIREP field values for a diverted flight, by name. Empty for any other flight,
     * and whatever can't be read is left out, so the flight still files.
     *
     * @return array<string, string>
     */
    public function fields(Pirep $pirep, array $payload): array
    {
        if (($payload['status'] ?? null) !== 'diverted') {
            return [];
        }

        $diversion = is_array($payload['diversion'] ?? null) ? $payload['diversion'] : [];

        $airport = strtoupper($this->text($diversion, 'actual_arrival'));
        if ($airport === '' || $airport === strtoupper($pirep->arr_airport_id)) {
            Log::warning('Stratos: PIREP '.$pirep->id.' is diverted, but without an airport to divert to. Filing it at '.$pirep->arr_airport_id);
            $airport = '';
        }

        // reason_text is only sent when the pilot typed their own
        $reason = $this->text($diversion, 'reason_text')
            ?: $this->text($diversion, 'reason_label')
            ?: $this->text($diversion, 'reason');

        return array_filter([
            self::AIRPORT_FIELD => $airport,
            self::REASON_FIELD => $reason,
        ], fn (string $value) => $value !== '');
    }

    /**
     * Finish a diversion once phpVMS has handled the filed PIREP. phpVMS moves the arrival
     * and clears the PIREP's flight, so the caller passes both as they were before that.
     * The PIREP is already filed, so a failure here is reported and goes no further.
     */
    public function finish(Pirep $pirep, string $plannedArrival, ?Flight $flight): void
    {
        if ($pirep->arr_airport_id === $plannedArrival) {
            Log::warning('Stratos: phpVMS left diverted PIREP '.$pirep->id.' at '.$plannedArrival
                .(setting('pireps.handle_diversion', false) ? ', it may not have the diversion airport' : ', its diversion handling is off'));

            return;
        }

        // phpVMS's nightly cleanup deletes a repositioning flight unless its PIREP has this status
        try {
            $pirep->update(['status' => PirepStatus::DIVERTED]);
        } catch (\Throwable $e) {
            Log::error('Stratos: marking PIREP '.$pirep->id.' as diverted failed');
            report($e);
        }

        try {
            if ((string) kvp(self::REPOSITIONING_KEY, '0') === '1') {
                $this->createRepositioningFlight($pirep, $plannedArrival, $flight);
            }
        } catch (DuplicateFlight) {
            Log::info('Stratos: no repositioning flight for PIREP '.$pirep->id.', phpVMS already has the same one');
        } catch (\Throwable $e) {
            Log::error('Stratos: creating a repositioning flight for PIREP '.$pirep->id.' failed');
            report($e);
        }
    }

    /**
     * The flight phpVMS makes itself when vmsACARS has free flights turned off, with a real flight time
     */
    private function createRepositioningFlight(Pirep $pirep, string $destination, ?Flight $flight): void
    {
        $from = $pirep->arr_airport_id;
        $subfleetId = $pirep->aircraft?->subfleet_id;

        // Back at the departure airport, the flight they were booked on already goes there
        if ($from === $pirep->dpt_airport_id) {
            return;
        }

        if ($flight === null || $subfleetId === null) {
            Log::info('Stratos: no repositioning flight for PIREP '.$pirep->id.', its flight or aircraft is gone');

            return;
        }

        // phpVMS's own rule. It also finds the flight phpVMS has just made for vmsACARS.
        $exists = Flight::where([
            'dpt_airport_id' => $from,
            'arr_airport_id' => $destination,
            'airline_id' => $flight->airline_id,
        ])->whereHas('subfleets', fn ($query) => $query->where('subfleet_id', $subfleetId))->exists();

        if ($exists) {
            Log::info('Stratos: no repositioning flight for PIREP '.$pirep->id.', one from '.$from.' to '.$destination.' exists');

            return;
        }

        $distance = $this->airports->calculateDistance($from, $destination);
        $minutes = (int) round(self::FIXED_MINUTES + ($distance?->internal() ?? 0) / self::AVERAGE_KNOTS * 60);

        $repositioning = DB::transaction(function () use ($pirep, $flight, $from, $destination, $distance, $minutes, $subfleetId) {
            $repositioning = $this->flights->createFlight([
                'airline_id' => $flight->airline_id,
                'flight_number' => $flight->flight_number,
                'callsign' => $flight->callsign,
                'route_code' => PirepStatus::DIVERTED,
                'dpt_airport_id' => $from,
                'arr_airport_id' => $destination,
                'distance' => $distance,
                'hours' => intdiv($minutes, 60),
                'minutes' => $minutes % 60,
                'flight_type' => $flight->flight_type,
                'notes' => 'DIVERTED FLIGHT RE-POSITIONING TO DESTINATION',
                'visible' => true,
                'active' => true,
                'user_id' => $pirep->user_id,
            ]);
            $repositioning->subfleets()->syncWithoutDetaching([$subfleetId]);

            return $repositioning;
        });

        Log::info('Stratos: repositioning flight '.$repositioning->id.' from '.$from.' to '.$destination.' created for PIREP '.$pirep->id);
    }

    private function text(array $data, string $key): string
    {
        return is_string($data[$key] ?? null) ? trim($data[$key]) : '';
    }
}
