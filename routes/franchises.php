<?php

use App\Http\Controllers\Admin\FranchiseController;
use App\Http\Controllers\Admin\FranchiseStickerController;
use App\Http\Controllers\Admin\FranchiseTransactionController;
use App\Http\Controllers\Admin\OwnerController;
use App\Http\Controllers\Admin\VehicleAssignmentController;
use Illuminate\Support\Facades\Route;

// Franchise Management
Route::get('/franchise', [FranchiseController::class, 'index'])
    ->middleware('can:view franchise')
    ->name('franchise.index');
Route::get('/franchise/{franchise}/details', [FranchiseController::class, 'details'])
    ->middleware('can:view franchise')->name('franchise.details');
Route::patch('/franchise/{franchise}/details', [FranchiseController::class, 'update'])
    ->middleware(['can:view franchise', 'can:edit franchise'])->name('franchise.details.update');
Route::get('/franchise/{franchise}/details/ownerships', [FranchiseController::class, 'previousOwnerships'])
    ->middleware(['can:view franchise', 'can:view ownerships'])->name('franchise.details.ownerships');
Route::patch('/franchise/{franchise}/details/owners/{ownership}', [OwnerController::class, 'updateCurrent'])
    ->middleware(['can:view franchise', 'can:edit franchise', 'can:view owners'])->whereNumber('ownership')->name('franchise.details.owner.update');
Route::patch('/franchise/{franchise}/details/vehicles/{vehicle}', [VehicleAssignmentController::class, 'updateCurrent'])
    ->middleware(['can:view franchise', 'can:update vehicle'])->whereNumber('vehicle')->name('franchise.details.vehicle.update');
Route::get('/franchise/{franchise}/transactions/options', [FranchiseTransactionController::class, 'options'])
    ->middleware('can:view franchise')->name('franchise.transactions.options');
Route::post('/franchise/{franchise}/transactions', [FranchiseTransactionController::class, 'store'])
    ->middleware('can:view franchise')->name('franchise.transactions.store');
Route::get('/franchise/{franchise}/transactions', [FranchiseController::class, 'transactions'])
    ->middleware('can:view franchise')->name('franchise.transactions');
Route::middleware(['can:view franchise', 'can:add vehicle'])->group(function () {
    Route::get('/franchise/{franchise}/vehicles', [VehicleAssignmentController::class, 'options'])->name('franchise.vehicles');
    Route::post('/franchise/{franchise}/vehicles', [VehicleAssignmentController::class, 'store'])->name('franchise.vehicles.store');
});
Route::get('/franchise/{franchise}/liner', [FranchiseController::class, 'linerOptions'])
    ->middleware('can:view franchise')->name('franchise.liner');
Route::patch('/franchise/{franchise}/liner', [FranchiseController::class, 'updateLiner'])
    ->middleware('can:view franchise')->name('franchise.liner.update');
Route::post('/franchise', [FranchiseController::class, 'store'])
    ->middleware('can:view franchise')->name('franchise.store');
Route::post('/franchise/{franchise}', [FranchiseController::class, 'update'])
    ->middleware(['can:view franchise', 'can:edit franchise'])->name('franchise.update');

// List stickers and request replacements for a franchise.
Route::middleware('can:view stickers')->prefix('stickers')->name('stickers.')->group(function () {
    Route::get('/', [FranchiseStickerController::class, 'index'])->name('index');
    Route::post('/{franchise}/replace', [FranchiseStickerController::class, 'replace'])
        ->middleware('can:process transactions')->name('replace');
});
