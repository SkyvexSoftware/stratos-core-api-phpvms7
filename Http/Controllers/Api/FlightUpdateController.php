<?php

namespace Modules\StratosCore\Http\Controllers\Api;

use App\Contracts\Controller;
use App\Events\AcarsUpdate;
use App\Events\PirepUpdated;
use App\Models\Acars;
use App\Models\Enums\AcarsType;
use App\Models\Pirep;
use App\Services\PirepService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Modules\StratosCore\Events\FlightUpdating;
use Modules\StratosCore\Support\PhaseMap;
use Modules\StratosCore\Support\PirepLookup;

class FlightUpdateController extends Controller
{
    /**
     * Phases that mean the aircraft has left the gate. The airborne ones cover a flight
     * tracked from mid-air. PAUSED never counts, since a pilot can pause at the gate.
     */
    private const BLOCK_OFF_PHASES = ['PUSH_BACK', 'TAXI', 'TAKE_OFF', 'CLIMB', 'CRUISE'];

    public function __construct(private readonly PirepService $pireps) {}

    /**
     * Apply a Stratos position report: the phase becomes the PIREP status and the
     * position goes on the flight path.
     */
    public function update(Request $request): JsonResponse|Response
    {
        $pirep = PirepLookup::forUser(Auth::user(), $request->input('uuid'));
        if ($pirep instanceof JsonResponse) {
            return $pirep;
        }

        event(new FlightUpdating($pirep));

        $phase = (string) $request->input('phase');
        $status = PhaseMap::toStatus($phase);
        if ($status !== null) {
            $pirep = $this->pireps->update($pirep->id, ['status' => $status] + $this->blockTimes($pirep, $phase));
            event(new PirepUpdated($pirep));
        }

        if (is_numeric($request->input('latitude')) && is_numeric($request->input('longitude'))) {
            $this->storePosition($pirep, $request);
        }

        // Keeps the PIREP looking live to phpVMS's cron when nothing else changed
        $pirep->touch();

        return response()->noContent();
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

    private function storePosition(Pirep $pirep, Request $request): void
    {
        Acars::create([
            'pirep_id' => $pirep->id,
            'type' => AcarsType::FLIGHT_PATH,
            'lat' => $request->input('latitude'),
            'lon' => $request->input('longitude'),
            'heading' => $request->input('heading'),
            'altitude_msl' => $request->input('altitude'),
            'gs' => $request->input('ground_speed'),
            // Sent only when the airline streams these fields for the phase
            'altitude_agl' => $this->number($request->input('altitude_agl')),
            'ias' => $this->number($request->input('indicated_airspeed')),
            'vs' => $this->number($request->input('vertical_speed')),
        ]);

        $pirep->unsetRelation('position');

        event(new AcarsUpdate($pirep, $pirep->position));
    }

    private function number(mixed $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }
}
