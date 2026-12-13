<?php

use Illuminate\Support\Facades\Route;
use Modules\StratosCore\Http\Controllers\Api\BookingController;
use Modules\StratosCore\Http\Controllers\Api\DataController;
use Modules\StratosCore\Http\Controllers\Api\FlightCancelController;
use Modules\StratosCore\Http\Controllers\Api\FlightCompleteController;
use Modules\StratosCore\Http\Controllers\Api\FlightPositionsController;
use Modules\StratosCore\Http\Controllers\Api\FlightStartController;
use Modules\StratosCore\Http\Controllers\Api\FlightUpdateController;
use Modules\StratosCore\Http\Controllers\Api\InfoController;
use Modules\StratosCore\Http\Controllers\Api\PilotController;
use Modules\StratosCore\Http\Controllers\Api\StatisticsController;
use Modules\StratosCore\Http\Middleware\BatchSecretAuth;
use Modules\StratosCore\Http\Middleware\StratosAuth;

// Laravel's built-in OPTIONS reply skips route middleware, so preflights match here and
// StratosHeaders answers them before the action runs
Route::options('{any}', [InfoController::class, 'index'])->where('any', '.*');

Route::get('/', [InfoController::class, 'index'])->name('info');

Route::post('/pilot/login', [PilotController::class, 'login'])->name('pilot.login');

// Skyvex Software's batched positions, authenticated by the webhook secret, not a pilot's key
Route::post('/flights/positions', [FlightPositionsController::class, 'store'])
    ->middleware(BatchSecretAuth::class)
    ->name('flights.positions');

Route::middleware(StratosAuth::class)->group(function () {
    Route::get('/pilot/verify', [PilotController::class, 'verify'])->name('pilot.verify');
    Route::get('/pilot/statistics', [StatisticsController::class, 'index'])->name('pilot.statistics');

    Route::get('/data/aircraft', [DataController::class, 'aircraft'])->name('data.aircraft');
    Route::get('/data/airports', [DataController::class, 'airports'])->name('data.airports');
    Route::get('/data/announcements', [DataController::class, 'announcements'])->name('data.announcements');
    Route::get('/data/news', [DataController::class, 'news'])->name('data.news');

    Route::get('/flights/bookings', [BookingController::class, 'index'])->name('flights.bookings');
    Route::get('/flights/bookings/{bid}/aircraft', [BookingController::class, 'aircraft'])->name('flights.bookings.aircraft');
    Route::post('/flights/change-aircraft', [BookingController::class, 'changeAircraft'])->name('flights.change-aircraft');
    Route::post('/flights/unbook', [BookingController::class, 'unbook'])->name('flights.unbook');
    Route::post('/flights/start', [FlightStartController::class, 'start'])->name('flights.start');
    Route::post('/flights/update', [FlightUpdateController::class, 'update'])->name('flights.update');
    Route::post('/flights/cancel', [FlightCancelController::class, 'cancel'])->name('flights.cancel');
    Route::post('/flights/complete', [FlightCompleteController::class, 'complete'])->name('flights.complete');
});
