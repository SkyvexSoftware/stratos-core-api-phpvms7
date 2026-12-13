<?php

namespace Modules\StratosCore\Services;

use App\Events\AcarsUpdate;
use App\Events\PirepUpdated;
use App\Models\Acars;
use App\Models\Enums\AcarsType;
use App\Models\Pirep;
use App\Services\PirepService;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Modules\StratosCore\Events\FlightUpdating;
use Modules\StratosCore\Support\PhaseMap;

/**
 * Writes one Stratos position report to a PIREP. /flights/update and /flights/positions both
 * go through here, so a position is stored the same way however it arrived.
 */
class PositionWriter
{
    /**
     * Phases that mean the aircraft has left the gate. The airborne ones cover a flight
     * tracked from mid-air. PAUSED never counts, since a pilot can pause at the gate.
     */
    private const BLOCK_OFF_PHASES = ['PUSH_BACK', 'TAXI', 'TAKE_OFF', 'CLIMB', 'CRUISE'];

    public function __construct(private readonly PirepService $pireps) {}

    /**
     * Apply a position report: the phase becomes the PIREP status and the position goes on
     * the flight path. $recordedAt dates the flight path row when the report is older than now.
     * Returns the PIREP as it is afterwards. The caller touches it once all its positions are in.
     *
     * @param  array<string, mixed>  $data  The body Stratos would post to /flights/update
     */
    public function write(Pirep $pirep, array $data, ?Carbon $recordedAt = null): Pirep
    {
        // Listeners read what Stratos sent through request(), which for a batch holds the whole
        // batch, so give them this position as well
        request()->merge($data);

        event(new FlightUpdating($pirep));

        $phase = (string) Arr::get($data, 'phase', '');
        $status = PhaseMap::toStatus($phase);
        if ($status !== null) {
            $pirep = $this->pireps->update($pirep->id, ['status' => $status] + $this->blockTimes($pirep, $phase));
            event(new PirepUpdated($pirep));
        }

        if (is_numeric(Arr::get($data, 'latitude')) && is_numeric(Arr::get($data, 'longitude'))) {
            $this->storePosition($pirep, $data, $recordedAt);
        }

        return $pirep;
    }

    /**
     * Block off on the first phase away from the gate and block on at the first DEBOARDING,
     * each stamped once. The raw column is read because phpVMS's cast turns null into now.
     */
    private function blockTimes(Pirep $pirep, string $phase): array
    {
        $times = [];

        if (in_array($phase, self::BLOCK_OFF_PHASES, true) && $pirep->getRawOriginal('block_off_time') === null) {
            $times['block_off_time'] = Carbon::now('UTC');
        }

        if ($phase === 'DEBOARDING' && $pirep->getRawOriginal('block_on_time') === null) {
            $times['block_on_time'] = Carbon::now('UTC');
        }

        return $times;
    }

    private function storePosition(Pirep $pirep, array $data, ?Carbon $recordedAt): void
    {
        $row = [
            'pirep_id' => $pirep->id,
            'type' => AcarsType::FLIGHT_PATH,
            'lat' => $data['latitude'],
            'lon' => $data['longitude'],
            'heading' => Arr::get($data, 'heading'),
            'altitude_msl' => Arr::get($data, 'altitude'),
            'gs' => Arr::get($data, 'ground_speed'),
            // Sent only when the airline streams these fields for the phase
            'altitude_agl' => $this->number(Arr::get($data, 'altitude_agl')),
            'ias' => $this->number(Arr::get($data, 'indicated_airspeed')),
            'vs' => $this->number(Arr::get($data, 'vertical_speed')),
        ];

        if ($recordedAt !== null) {
            $row['created_at'] = $recordedAt;
            $row['updated_at'] = $recordedAt;
        }

        Acars::create($row);

        $pirep->unsetRelation('position');

        event(new AcarsUpdate($pirep, $pirep->position));
    }

    private function number(mixed $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }
}
