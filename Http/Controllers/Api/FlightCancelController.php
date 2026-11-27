<?php

namespace Modules\StratosCore\Http\Controllers\Api;

use App\Contracts\Controller;
use App\Models\Enums\PirepState;
use App\Models\Pirep;
use App\Services\PirepService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Modules\StratosCore\Events\FlightCancelling;
use Modules\StratosCore\Exceptions\FlightBlocked;
use Modules\StratosCore\Support\PirepLookup;

class FlightCancelController extends Controller
{
    public function __construct(private readonly PirepService $pireps) {}

    /**
     * Cancel the pilot's flight. Stratos sends no body, so without a tracking_id the most
     * recently updated flight in progress is the one cancelled.
     */
    public function cancel(Request $request): JsonResponse|Response
    {
        $user = Auth::user();

        // phpVMS's ApiAuth merges the signed in user into the input
        $trackingId = $request->except('user')['tracking_id'] ?? null;

        if ($trackingId !== null) {
            $pirep = PirepLookup::forUser($user, $trackingId);
            if ($pirep instanceof JsonResponse) {
                return $pirep;
            }
        } else {
            $pirep = Pirep::where('user_id', $user->id)
                ->whereIn('state', [PirepState::IN_PROGRESS, PirepState::PAUSED])
                ->orderByDesc('updated_at')
                ->first();
            if ($pirep === null) {
                return response()->json(['message' => 'No flight in progress'], 404);
            }
        }

        // A listener's writes and phpVMS's cancel stand or fall together
        try {
            DB::transaction(function () use ($pirep) {
                event(new FlightCancelling($pirep));

                $this->pireps->cancel($pirep);
            });
        } catch (FlightBlocked $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->noContent();
    }
}
