<?php

use Illuminate\Support\Facades\Route;
use Modules\StratosCore\Http\Controllers\Api\DataController;
use Modules\StratosCore\Http\Controllers\Api\InfoController;
use Modules\StratosCore\Http\Controllers\Api\PilotController;
use Modules\StratosCore\Http\Controllers\Api\StatisticsController;
use Modules\StratosCore\Http\Middleware\StratosAuth;

// Laravel's built-in OPTIONS reply skips route middleware, so preflights match here and
// StratosHeaders answers them before the action runs
Route::options('{any}', [InfoController::class, 'index'])->where('any', '.*');

Route::get('/', [InfoController::class, 'index'])->name('info');

Route::post('/pilot/login', [PilotController::class, 'login'])->name('pilot.login');

Route::middleware(StratosAuth::class)->group(function () {
    Route::get('/pilot/verify', [PilotController::class, 'verify'])->name('pilot.verify');
    Route::get('/pilot/statistics', [StatisticsController::class, 'index'])->name('pilot.statistics');

    Route::get('/data/aircraft', [DataController::class, 'aircraft'])->name('data.aircraft');
    Route::get('/data/airports', [DataController::class, 'airports'])->name('data.airports');
    Route::get('/data/announcements', [DataController::class, 'announcements'])->name('data.announcements');
    Route::get('/data/news', [DataController::class, 'news'])->name('data.news');
});
