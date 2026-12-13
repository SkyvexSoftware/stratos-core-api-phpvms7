<?php

namespace Modules\StratosCore\Http\Controllers\Api;

use App\Contracts\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Modules\StratosCore\Services\PositionWriter;
use Modules\StratosCore\Support\PirepLookup;

class FlightUpdateController extends Controller
{
    public function __construct(private readonly PositionWriter $positions) {}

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

        $pirep = $this->positions->write($pirep, $request->all());

        // Keeps the PIREP looking live to phpVMS's cron when nothing else changed
        $pirep->touch();

        return response()->noContent();
    }
}
