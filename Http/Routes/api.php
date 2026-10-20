<?php

use Illuminate\Support\Facades\Route;
use Modules\StratosCore\Http\Controllers\Api\InfoController;

Route::get('/', [InfoController::class, 'index'])->name('info');
