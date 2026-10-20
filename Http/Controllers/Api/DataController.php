<?php

namespace Modules\StratosCore\Http\Controllers\Api;

use App\Contracts\Controller;
use App\Models\Aircraft;
use App\Models\Airport;
use App\Models\Enums\AircraftStatus;
use App\Models\News;
use Illuminate\Http\JsonResponse;

class DataController extends Controller
{
    /**
     * Active aircraft. phpVMS has no ceiling or capacity columns, so those are null.
     */
    public function aircraft(): JsonResponse
    {
        $aircraft = Aircraft::with(['subfleet.ranks'])
            ->where('status', AircraftStatus::ACTIVE)
            ->orderBy('registration')
            ->get()
            ->map(fn (Aircraft $a) => [
                'id' => $a->id,
                'code' => $a->icao ?: $a->subfleet?->type,
                'name' => $a->name,
                'registration' => $a->registration,
                'service_ceiling' => null,
                'maximum_passengers' => null,
                'maximum_cargo' => null,
                'minimum_rank' => $a->subfleet?->ranks->sortBy('hours')->first()?->name,
            ]);

        return response()->json($aircraft->values());
    }

    public function airports(): JsonResponse
    {
        $airports = Airport::orderBy('icao')
            ->get(['icao', 'name', 'lat', 'lon'])
            ->map(fn (Airport $a) => [
                'code' => $a->icao,
                'name' => $a->name,
                'latitude' => $a->lat,
                'longitude' => $a->lon,
            ]);

        return response()->json($airports->values());
    }

    /**
     * phpVMS news posts, newest first
     */
    public function announcements(): JsonResponse
    {
        $news = News::orderBy('created_at', 'desc')
            ->orderBy('id', 'desc')
            ->get()
            ->map(fn (News $n) => [
                'id' => $n->id,
                'title' => $n->subject,
                'subtitle' => null,
                'body' => $n->body,
                'link' => null,
                'image' => null,
                'publish_date' => $n->created_at?->toIso8601String(),
            ]);

        return response()->json($news->values());
    }

    /**
     * phpVMS news posts in the legacy news shape, newest first
     */
    public function news(): JsonResponse
    {
        $news = News::with('user')
            ->orderBy('created_at', 'desc')
            ->orderBy('id', 'desc')
            ->get()
            ->map(fn (News $n) => [
                'title' => $n->subject,
                'body' => $n->body,
                'posted_at' => $n->created_at?->toIso8601String(),
                'posted_by' => $n->user?->name,
            ]);

        return response()->json($news->values());
    }
}
