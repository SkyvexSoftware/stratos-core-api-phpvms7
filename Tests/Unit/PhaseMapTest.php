<?php

namespace Modules\StratosCore\Tests\Unit;

use Modules\StratosCore\Support\PhaseMap;
use Modules\StratosCore\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class PhaseMapTest extends TestCase
{
    public static function phases(): array
    {
        return [
            ['BOARDING', 'BST'], ['PUSH_BACK', 'PBT'], ['TAXI', 'TXI'], ['TAKE_OFF', 'TOF'],
            ['CLIMB', 'ICL'], ['CRUISE', 'ENR'], ['APPROACH', 'TEN'], ['FINAL', 'FIN'],
            ['LANDED', 'LAN'], ['DEBOARDING', 'ARR'], ['PAUSED', 'PSD'],
        ];
    }

    #[DataProvider('phases')]
    public function test_phase_maps_to_status(string $phase, string $status): void
    {
        $this->assertSame($status, PhaseMap::toStatus($phase));
    }

    public static function unmapped(): array
    {
        // phpVMS has no status for these, so the PIREP keeps the one it has
        return [['DESCENT'], ['GO_AROUND'], ['REJECTED_TAKE_OFF'], ['TAXI_TO_GATE'], ['UNKNOWN']];
    }

    #[DataProvider('unmapped')]
    public function test_phase_without_a_phpvms_status_maps_to_null(string $phase): void
    {
        $this->assertNull(PhaseMap::toStatus($phase));
    }
}
