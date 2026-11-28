<?php

use Illuminate\Support\Facades\Route;
use Modules\StratosCore\Http\Controllers\Admin\AdminController;

Route::get('/', [AdminController::class, 'index'])->name('index');
Route::post('/', [AdminController::class, 'update'])->name('update');
