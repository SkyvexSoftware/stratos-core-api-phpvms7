<?php

namespace Modules\StratosCore\Events;

use App\Models\Pirep;
use Modules\StratosCore\Models\LandingReport;

/**
 * Dispatched once a flight is filed and its landing report is saved. Not dispatched
 * for a flight Stratos sent without a landing report.
 */
class LandingReportStored
{
    public function __construct(
        public Pirep $pirep,
        public LandingReport $report
    ) {}
}
