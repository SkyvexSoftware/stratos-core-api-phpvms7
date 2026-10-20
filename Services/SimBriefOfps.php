<?php

namespace Modules\StratosCore\Services;

use App\Contracts\Service;
use App\Models\Flight;
use App\Models\PirepFare;
use App\Models\SimBrief;
use App\Models\User;
use Carbon\Carbon;

/**
 * SimBrief OFPs a pilot generated on the phpVMS website and hasn't flown yet
 */
class SimBriefOfps extends Service
{
    /**
     * The newest OFP for this flight that isn't attached to a PIREP and hasn't expired
     */
    public function unusedFor(User $user, Flight $flight): ?SimBrief
    {
        $expire_time = Carbon::now('UTC')->subHours((int) setting('simbrief.expire_hours', 6));

        return SimBrief::where(['user_id' => $user->id, 'flight_id' => $flight->id])
            ->whereNull('pirep_id')
            ->where('created_at', '>', $expire_time)
            ->orderBy('created_at', 'desc')
            ->first();
    }

    /**
     * The load the OFP was planned with, as fares for PirepService::prefile and file
     *
     * @return PirepFare[]
     */
    public function faresFor(SimBrief $ofp): array
    {
        $fares = [];
        foreach (json_decode($ofp->fare_data ?? '[]', true) ?: [] as $fare) {
            $fares[] = new PirepFare([
                'fare_id' => $fare['id'],
                'count' => $fare['count'],
            ]);
        }

        return $fares;
    }

    /**
     * The OFP's plan: route fixes, route string, flight level and air distance (nmi).
     * Null when the OFP has no XML to read.
     *
     * @return ?array{fixes: string[], route: string, level: int, distance: float}
     */
    public function planFor(SimBrief $ofp): ?array
    {
        if ($ofp->xml === null) {
            return null;
        }

        $fixes = [];
        foreach ($ofp->xml->getRoute() as $fix) {
            $fixes[] = (string) $fix->ident;
        }

        return [
            'fixes' => $fixes,
            'route' => $ofp->xml->getRouteString(),
            'level' => intdiv((int) $ofp->xml->general->initial_altitude, 100),
            'distance' => (float) $ofp->xml->general->air_distance,
        ];
    }
}
