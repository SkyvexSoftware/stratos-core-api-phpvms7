<?php

namespace Modules\StratosCore\Support;

use App\Models\Enums\PirepStatus;

class PhaseMap
{
    private const PHASES = [
        'BOARDING' => PirepStatus::BOARDING,
        'PUSH_BACK' => PirepStatus::PUSHBACK_TOW,
        'TAXI' => PirepStatus::TAXI,
        'TAKE_OFF' => PirepStatus::TAKEOFF,
        'CLIMB' => PirepStatus::INIT_CLIM,
        'CRUISE' => PirepStatus::ENROUTE,
        'APPROACH' => PirepStatus::APPROACH,
        'FINAL' => PirepStatus::ON_FINAL,
        'LANDED' => PirepStatus::LANDED,
        'DEBOARDING' => PirepStatus::ARRIVED,
        'PAUSED' => PirepStatus::PAUSED,
    ];

    /**
     * The phpVMS status for a Stratos flight phase, or null when the status should be left alone
     */
    public static function toStatus(string $phase): ?string
    {
        return self::PHASES[$phase] ?? null;
    }
}
