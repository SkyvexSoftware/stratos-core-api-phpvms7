<?php

namespace Modules\StratosCore\Services;

use App\Contracts\Service;
use App\Models\Aircraft;
use App\Models\Bid;
use App\Models\Enums\AircraftState;
use App\Models\Enums\AircraftStatus;
use App\Models\Enums\Days;
use App\Models\Flight;
use App\Models\User;
use App\Services\UserService;
use Illuminate\Support\Collection;

/**
 * Shapes phpVMS bids as Stratos bookings
 */
class Bookings extends Service
{
    public function __construct(
        private readonly SimBriefOfps $ofps,
        private readonly UserService $users
    ) {}

    /**
     * Find one of the pilot's bids
     */
    public function findBid(User $user, mixed $bid_id): ?Bid
    {
        return Bid::with(['aircraft', 'flight', 'flight.airline'])
            ->where(['id' => $bid_id, 'user_id' => $user->id])
            ->first();
    }

    /**
     * A bid as a Stratos booking. An unused OFP's plan takes the place of the schedule's.
     */
    public function toBooking(Bid $bid): array
    {
        $flight = $bid->flight;

        $route = array_values(array_filter(preg_split('/\s+/', trim($flight->route ?? ''))));
        $level = $flight->level;
        $distance = round($flight->distance->toUnit('nmi'), 2);

        $ofp = $this->ofps->unusedFor($bid->user, $flight);
        $plan = $ofp ? $this->ofps->planFor($ofp) : null;
        if ($plan !== null) {
            $route = $plan['fixes'];
            $level = $plan['level'];
            $distance = $plan['distance'];
        }

        $days = [];
        foreach (Days::$labels as $day => $label) {
            if (Days::in($flight->days, $day)) {
                $days[] = __($label);
            }
        }

        return [
            'bid_id' => $bid->id,
            'code' => $flight->airline->icao,
            'number' => (string) $flight->flight_number,
            'departure_airport' => $flight->dpt_airport_id,
            'arrival_airport' => $flight->arr_airport_id,
            'route' => $route,
            'flight_level' => (string) $level,
            'distance' => (float) $distance,
            'flight_time' => round($flight->flight_time / 60, 2),
            'aircraft' => $bid->aircraft_id,
            'aircraft_id' => $bid->aircraft_id,
            'aircraft_changeable' => $this->aircraftChangeable($bid),
            'departure_time' => $flight->dpt_time,
            'arrival_time' => $flight->arr_time,
            'days_of_week' => $days,
            'notes' => $flight->notes,
            'logo_light' => $flight->airline->logo ?: null,
            'logo_dark' => null,
        ];
    }

    /**
     * With bids.block_aircraft on, the aircraft is reserved when the bid is made and
     * phpVMS has no way to swap it, so only a bid without one can be given one
     */
    public function aircraftChangeable(Bid $bid): bool
    {
        return ! (setting('bids.block_aircraft', false) && $bid->aircraft_id !== null);
    }

    /**
     * Aircraft the pilot may fly on this flight, by the same rules as phpVMS's
     * GET /api/flights/{id}/aircraft: the flight's subfleets the pilot is allowed,
     * parked and active, at the departure airport if required, and not held by a
     * bid or an unused OFP when those settings block aircraft
     */
    public function allowedAircraft(User $user, Flight $flight): Collection
    {
        $user_subfleets = $this->users->getAllowableSubfleets($user)->pluck('id')->toArray();
        $flight_subfleets = $flight->subfleets()->pluck('subfleets.id')->toArray();

        $subfleet_ids = filled($flight_subfleets) ? array_intersect($user_subfleets, $flight_subfleets) : $user_subfleets;

        $where = [
            'state' => AircraftState::PARKED,
            'status' => AircraftStatus::ACTIVE,
        ];

        if (setting('pireps.only_aircraft_at_dpt_airport')) {
            $where['airport_id'] = $flight->dpt_airport_id;
        }

        return Aircraft::with('subfleet')->where($where)
            ->when(setting('simbrief.block_aircraft'), function ($query) {
                return $query->whereDoesntHave('simbriefs', fn ($q) => $q->whereNull('pirep_id'));
            })->when(setting('bids.block_aircraft'), function ($query) {
                return $query->doesntHave('bid');
            })->whereIn('subfleet_id', $subfleet_ids)
            ->orderBy('icao')->orderBy('registration')
            ->get();
    }

    /**
     * The aircraft to start a flight in: the bid's, then the OFP's, then the first
     * allowed aircraft whose ICAO type matches the one loaded in the simulator
     */
    public function aircraftForStart(Bid $bid, ?Aircraft $ofp_aircraft, ?string $icao): ?Aircraft
    {
        if ($bid->aircraft !== null) {
            return $bid->aircraft;
        }

        if ($ofp_aircraft !== null) {
            return $ofp_aircraft;
        }

        if (blank($icao)) {
            return null;
        }

        return $this->allowedAircraft($bid->user, $bid->flight)
            ->first(fn (Aircraft $a) => strcasecmp((string) $a->icao, $icao) === 0);
    }
}
