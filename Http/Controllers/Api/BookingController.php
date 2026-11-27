<?php

namespace Modules\StratosCore\Http\Controllers\Api;

use App\Contracts\Controller;
use App\Models\Aircraft;
use App\Models\Bid;
use App\Services\BidService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Modules\StratosCore\Services\Bookings;

class BookingController extends Controller
{
    public function __construct(
        private readonly BidService $bids,
        private readonly Bookings $bookings
    ) {}

    /**
     * The pilot's bids
     */
    public function index(): JsonResponse
    {
        $user = Auth::user();

        $bookings = $this->bids->findBidsForUser($user, [])
            ->filter(fn (Bid $bid) => $bid->flight !== null)
            ->map(fn (Bid $bid) => $this->bookings->toBooking($bid->setRelation('user', $user)));

        return response()->json($bookings->values());
    }

    /**
     * Aircraft the pilot may pick for a booking
     */
    public function aircraft(string $bid_id): JsonResponse
    {
        $user = Auth::user();

        $bid = $this->bookings->findBid($user, $bid_id);
        if ($bid === null) {
            return response()->json(['message' => 'Booking not found'], 404);
        }

        $aircraft = $this->bookings->allowedAircraft($user, $bid->flight)
            ->map(fn (Aircraft $a) => [
                'id' => $a->id,
                'name' => $a->name,
                'registration' => $a->registration,
                'icao' => $a->icao,
                'subfleet' => $a->subfleet?->name,
            ]);

        return response()->json([
            'changeable' => $this->bookings->aircraftChangeable($bid),
            'aircraft' => $aircraft->values(),
        ]);
    }

    /**
     * Put a different aircraft on a booking
     */
    public function changeAircraft(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'bid_id' => 'required|integer',
            'aircraft_id' => 'required|integer',
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => $validator->errors()->first()], 422);
        }

        $data = $validator->validated();

        $user = Auth::user();

        $bid = $this->bookings->findBid($user, $data['bid_id']);
        if ($bid === null) {
            return response()->json(['message' => 'Booking not found'], 404);
        }

        if (! $this->bookings->aircraftChangeable($bid)) {
            return response()->json(['message' => 'Your airline reserved this aircraft when you booked, so it can\'t be changed. Remove the booking and book again to pick another.'], 422);
        }

        if (! $this->bookings->allowedAircraft($user, $bid->flight)->contains('id', $data['aircraft_id'])) {
            return response()->json(['message' => 'That aircraft isn\'t available to you for this flight'], 422);
        }

        $bid->aircraft_id = $data['aircraft_id'];
        $bid->save();

        return response()->json($this->bookings->toBooking($bid));
    }

    /**
     * Remove a booking
     */
    public function unbook(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), ['bid_id' => 'required|integer']);
        if ($validator->fails()) {
            return response()->json(['message' => $validator->errors()->first()], 422);
        }

        $user = Auth::user();

        $bid = $this->bookings->findBid($user, $validator->validated()['bid_id']);
        if ($bid === null) {
            return response()->json(['message' => 'Booking not found'], 404);
        }

        // removeBid() deletes the bid, then the unused OFP and the flight's bid flag
        DB::transaction(fn () => $this->bids->removeBid($bid->flight, $user));

        return response()->json(['bid_id' => $bid->id]);
    }
}
