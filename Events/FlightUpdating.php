<?php

namespace Modules\StratosCore\Events;

use App\Models\Pirep;

/**
 * Dispatched before a flight update is applied. A listener reads what Stratos sent,
 * including any extra fields the airline configured, through request().
 */
class FlightUpdating
{
    public function __construct(public Pirep $pirep) {}
}
