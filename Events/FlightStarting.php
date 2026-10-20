<?php

namespace Modules\StratosCore\Events;

use App\Models\Bid;
use App\Models\User;

/**
 * Dispatched before a flight is prefiled from a booking. A listener reads what
 * Stratos sent through request(), and may throw FlightBlocked to stop the start
 * with a message the pilot sees.
 */
class FlightStarting
{
    public function __construct(
        public User $user,
        public Bid $bid
    ) {}
}
