<?php

namespace Modules\StratosCore\Http\Controllers\Api;

use App\Contracts\Controller;
use App\Models\Enums\PirepState;
use App\Models\Pirep;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;

class StatisticsController extends Controller
{
    public function index(): JsonResponse
    {
        $user = Auth::user();

        $averageLandingRate = Pirep::where('user_id', $user->id)
            ->where('state', PirepState::ACCEPTED)
            ->whereNotNull('landing_rate')
            ->avg('landing_rate');

        $pirepsFiled = Pirep::where('user_id', $user->id)
            ->whereIn('state', [PirepState::PENDING, PirepState::ACCEPTED, PirepState::REJECTED])
            ->count();

        return response()->json([
            'hours_flown' => round($user->flight_time / 60, 1),
            'flights_flown' => $user->flights,
            'average_landing_rate' => $averageLandingRate === null ? null : round((float) $averageLandingRate, 1),
            'pireps_filed' => $pirepsFiled,
            'total_pay' => $user->journal ? (float) $user->journal->balance->getValue() : null,
            'flight_streak' => null,
            'location' => $user->curr_airport_id,
            'ff_level' => null,
            'ff_status' => null,
            'rank_image' => $user->rank?->image_url ?? '',
        ]);
    }
}
