<?php

namespace Modules\StratosCore\Events;

use App\Models\Pirep;

/**
 * Dispatched before a completed flight is filed. A listener reads the flight report
 * Stratos sent through request(): the JSON body, or for a multipart upload the
 * "payload" field and request()->allFiles() (plugin_data refers to a file as
 * {"$file": "<part name>"}). The module keeps only the landing report, so a listener
 * stores whatever else it wants. A listener may throw FlightBlocked to stop the
 * filing with a message the pilot sees.
 */
class FlightCompleting
{
    public function __construct(public Pirep $pirep) {}
}
