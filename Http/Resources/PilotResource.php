<?php

namespace Modules\StratosCore\Http\Resources;

use App\Models\Rank;
use App\Models\User;

class PilotResource
{
    /**
     * The pilot identity Stratos expects from /pilot/login and /pilot/verify
     */
    public static function fromUser(User $user): array
    {
        [$first_name, $last_name] = array_pad(explode(' ', trim($user->name), 2), 2, '');

        $rank = $user->rank;

        return [
            'db_id' => $user->id,
            'pilot_id' => $user->ident,
            'first_name' => $first_name,
            'last_name' => $last_name,
            'email' => $user->email,
            'rank' => $rank?->name ?? '',
            // The contract's 0-based tier: how many ranks need fewer hours than the pilot's
            'rank_level' => $rank ? Rank::where('hours', '<', $rank->hours)->count() : 0,
            'rank_image' => $rank?->image_url ?? '',
            'avatar' => $user->resolveAvatarUrl() ?? '',
            'profile_url' => route('frontend.profile.show', [$user->id]),
        ];
    }
}
