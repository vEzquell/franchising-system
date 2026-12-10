<?php

use App\Http\Controllers\Admin\LinerController;
use Illuminate\Support\Facades\Route;

// List liners and maintain their names and routes.
Route::middleware('can:view liners')->prefix('liners')->name('liners.')->group(function () {
    Route::get('/', [LinerController::class, 'index'])->name('index');
    Route::post('/', [LinerController::class, 'store'])->name('store');
    Route::post('/{liner}', [LinerController::class, 'update'])->name('update');
});
