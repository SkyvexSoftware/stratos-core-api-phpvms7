<?php

namespace Modules\StratosCore\Tests;

use Illuminate\Support\Facades\Artisan;
use Modules\StratosCore\Providers\EventServiceProvider;
use Modules\StratosCore\Providers\RouteServiceProvider;
use Modules\StratosCore\Providers\StratosCoreServiceProvider;
use Tests\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // The app boots against an empty database, so nwidart skips the module's
        // providers. Register them now that the base TestCase has enabled the module.
        $this->app->register(StratosCoreServiceProvider::class);
        $this->app->register(EventServiceProvider::class);
        $this->app->register(RouteServiceProvider::class);

        Artisan::call('module:migrate', ['module' => 'StratosCore', '--force' => true]);
    }
}
