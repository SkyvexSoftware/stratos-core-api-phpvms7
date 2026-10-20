<?php

namespace Modules\StratosCore\Events;

use App\Models\Pirep;

/**
 * Dispatched before a flight is cancelled. A listener may throw FlightBlocked to
 * stop the cancel with a message the pilot sees.
 */
class FlightCancelling
{
    public function __construct(public Pirep $pirep) {}
}
