<?php

namespace Modules\StratosCore\Providers;

use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Support\Facades\Route;
use Modules\StratosCore\Http\Middleware\StratosHeaders;

class RouteServiceProvider extends ServiceProvider
{
    public function map(): void
    {
        Route::group([
            'as' => 'api.stratos.',
            'prefix' => 'api/stratos',
            'middleware' => ['api', StratosHeaders::class],
        ], __DIR__.'/../Http/Routes/api.php');
    }
}
