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
use Illuminate\Support\Facades\Auth;
use Modules\StratosCore\Events\FlightUpdating;
use Modules\StratosCore\Support\PhaseMap;
use Modules\StratosCore\Support\PirepLookup;

class FlightUpdateController extends Controller
{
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

        $status = PhaseMap::toStatus((string) $request->input('phase'));
        if ($status !== null) {
            $pirep = $this->pireps->update($pirep->id, ['status' => $status]);
            event(new PirepUpdated($pirep));
        }

        if (is_numeric($request->input('latitude')) && is_numeric($request->input('longitude'))) {
            $this->storePosition($pirep, $request);
        }

        // Keeps the PIREP looking live to phpVMS's cron when nothing else changed
        $pirep->touch();

        return response()->noContent();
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
        ]);

        $pirep->unsetRelation('position');

        event(new AcarsUpdate($pirep, $pirep->position));
    }
}
