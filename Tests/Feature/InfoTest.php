<?php

namespace Modules\StratosCore\Tests\Feature;

use Modules\StratosCore\Tests\TestCase;

class InfoTest extends TestCase
{
    public function test_root_identifies_as_stratos(): void
    {
        $this->get('/api/stratos')
            ->assertOk()
            ->assertJson(['handler' => 'Stratos', 'api_version' => '1.0.1', 'module' => 'StratosCore']);
    }
}
