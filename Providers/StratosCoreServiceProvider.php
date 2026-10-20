<?php

namespace Modules\StratosCore\Providers;

use App\Contracts\Modules\ServiceProvider;

class StratosCoreServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../Database/migrations');
    }
}
