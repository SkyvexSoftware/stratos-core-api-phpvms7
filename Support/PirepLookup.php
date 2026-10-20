<?php

namespace Modules\StratosCore\Support;

use App\Models\Enums\PirepState;
use App\Models\Pirep;
use App\Models\User;
use Illuminate\Http\JsonResponse;

class PirepLookup
{
    /**
     * Find the pilot's PIREP for a Stratos tracking id. Returns a 404 when it is missing or
     * someone else's, and a 409 carrying its state when it is no longer in flight, which is how
     * Stratos learns the flight was filed or cancelled.
     */
    public static function forUser(User $user, mixed $trackingId): Pirep|JsonResponse
    {
        $pirep = is_scalar($trackingId) ? Pirep::where(['id' => $trackingId, 'user_id' => $user->id])->first() : null;
        if ($pirep === null) {
            return response()->json(['message' => 'PIREP not found'], 404);
        }

        if (! in_array($pirep->state, [PirepState::IN_PROGRESS, PirepState::PAUSED], true)) {
            return response()->json(['message' => 'PIREP is no longer in progress', 'state' => $pirep->state], 409);
        }

        return $pirep;
    }
}
