<?php

namespace Modules\StratosCore\Providers;

use App\Contracts\Modules\ServiceProvider;
use App\Services\ModuleService;

class StratosCoreServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../Config/config.php', 'stratos');
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../Database/migrations');
        $this->loadViewsFrom(__DIR__.'/../Resources/views', 'stratos');

        $this->registerLinks();
    }

    public function registerLinks(): void
    {
        app(ModuleService::class)->addAdminLink('Stratos', '/admin/stratos', 'pe-7s-plane');
    }
}
