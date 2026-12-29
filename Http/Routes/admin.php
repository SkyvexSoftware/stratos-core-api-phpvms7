<?php

use Illuminate\Support\Facades\Route;
use Modules\StratosCore\Http\Controllers\Admin\AdminController;

Route::get('/', [AdminController::class, 'index'])->name('index');
Route::post('/', [AdminController::class, 'update'])->name('update');
Route::post('/fields', [AdminController::class, 'fields'])->name('fields');
Route::post('/diversions', [AdminController::class, 'diversions'])->name('diversions');
Route::post('/secret', [AdminController::class, 'secret'])->name('secret');
