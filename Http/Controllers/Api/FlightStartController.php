<?php

namespace Modules\StratosCore\Http\Controllers\Api;

use App\Contracts\Controller;
use App\Exceptions\AbstractHttpException;
use App\Models\Aircraft;
use App\Models\Bid;
use App\Models\Enums\PirepFieldSource;
use App\Models\Enums\PirepSource;
use App\Models\Enums\PirepState;
use App\Models\Pirep;
use App\Models\PirepFieldValue;
use App\Models\SimBrief;
use App\Services\PirepService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Modules\StratosCore\Events\FlightStarting;
use Modules\StratosCore\Exceptions\FlightBlocked;
use Modules\StratosCore\Services\Bookings;
use Modules\StratosCore\Services\FlightLoads;
use Modules\StratosCore\Services\SimBriefOfps;

class FlightStartController extends Controller
{
    public function __construct(
        private readonly Bookings $bookings,
        private readonly SimBriefOfps $ofps,
        private readonly FlightLoads $loads,
        private readonly PirepService $pireps
    ) {}

    /**
     * Prefile a PIREP from a booking, with the load from the pilot's SimBrief OFP when
     * they have one, or else from phpVMS's load factors. The PIREP id is the tracking id
     * Stratos sends with each update.
     */
    public function start(Request $request): JsonResponse
    {
        // phpVMS's API handler turns a ValidationException into a 400 without a message
        $validator = Validator::make($request->all(), ['bid_id' => 'required|integer']);
        if ($validator->fails()) {
            return response()->json(['message' => $validator->errors()->first()], 422);
        }

        $user = Auth::user();

        $bid = $this->bookings->findBid($user, $request->input('bid_id'));
        if ($bid === null || $bid->flight === null) {
            return response()->json(['message' => 'Booking not found'], 404);
        }

        try {
            [$pirep, $prefiled] = DB::transaction(function () use ($user, $bid, $request) {
                // A second start for the same booking waits here, then picks up the first one's PIREP
                Bid::lockForUpdate()->find($bid->id);

                // Pick up a flight already in progress on this booking, e.g. Stratos restarted
                $pirep = Pirep::where([
                    'user_id' => $user->id,
                    'flight_id' => $bid->flight_id,
                    'state' => PirepState::IN_PROGRESS,
                ])->orderBy('created_at', 'desc')->first();

                if ($pirep !== null) {
                    return [$pirep, false];
                }

                event(new FlightStarting($user, $bid));

                $ofp = $this->ofps->unusedFor($user, $bid->flight);
                $aircraft = $this->bookings->aircraftForStart($bid, $ofp?->aircraft, $request->input('aircraft_icao'));
                if ($aircraft === null) {
                    // Thrown rather than returned, so a FlightStarting listener's writes roll back too
                    throw new FlightBlocked('Pick an aircraft for this booking in Stratos before starting.');
                }

                $fields = [
                    new PirepFieldValue([
                        'name' => 'Filed by',
                        'value' => 'Stratos ACARS',
                        'source' => PirepFieldSource::ACARS,
                    ]),
                ];

                $fares = $ofp ? $this->ofps->faresFor($ofp) : [];
                if ($fares === []) {
                    $fares = $this->loads->generate($bid->flight, $aircraft);
                }

                // prefile() saves the PIREP, then its OFP, fields and fares, so a failure part way
                // would otherwise leave a PIREP the next start resumes without its load
                return [$this->pireps->prefile($user, $this->pirepAttrs($bid, $aircraft, $ofp), $fields, $fares), true];
            });
        } catch (FlightBlocked|AbstractHttpException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        if ($prefiled) {
            Log::info('Stratos: PIREP prefiled, pirep_id: '.$pirep->id.', user_id: '.$user->id);
        }

        return response()->json(['tracking_id' => $pirep->id]);
    }

    private function pirepAttrs(Bid $bid, Aircraft $aircraft, ?SimBrief $ofp): array
    {
        $flight = $bid->flight;

        $attrs = [
            'airline_id' => $flight->airline_id,
            'flight_id' => $flight->id,
            'aircraft_id' => $aircraft->id,
            'flight_number' => $flight->flight_number,
            'route_code' => $flight->route_code,
            'route_leg' => $flight->route_leg,
            'dpt_airport_id' => $flight->dpt_airport_id,
            'arr_airport_id' => $flight->arr_airport_id,
            'alt_airport_id' => $flight->alt_airport_id,
            'level' => $flight->level,
            'planned_distance' => $flight->distance->internal(),
            'planned_flight_time' => $flight->flight_time,
            'route' => $flight->route,
            'source' => PirepSource::ACARS,
            'source_name' => 'Stratos ACARS',
        ];

        // Without it phpVMS assumes a scheduled passenger flight
        if (filled($flight->flight_type)) {
            $attrs['flight_type'] = $flight->flight_type;
        }

        if ($ofp !== null) {
            $attrs['simbrief_id'] = $ofp->id;

            $plan = $this->ofps->planFor($ofp);
            if ($plan !== null) {
                $attrs['level'] = $plan['level'];
                $attrs['planned_distance'] = $plan['distance'];
                $attrs['route'] = $plan['route'];
            }
        }

        return $attrs;
    }
}
