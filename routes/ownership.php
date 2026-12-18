<?php

use App\Http\Controllers\Admin\OwnerController;
use App\Http\Controllers\Admin\OwnershipController;
use Illuminate\Support\Facades\Route;

// Ownership records and historical documents
Route::middleware('can:view ownerships')->prefix('ownerships')->name('ownerships.')->group(function () {
    Route::get('/', [OwnershipController::class, 'index'])->name('index');
    Route::post('/', [OwnershipController::class, 'store'])->name('store');
    Route::get('/options/franchises', [OwnershipController::class, 'franchises'])->name('franchises');
    Route::get('/options/owners', [OwnershipController::class, 'owners'])->name('owners');
    Route::get('/{ownership}', [OwnershipController::class, 'show'])->name('show');
    Route::post('/{ownership}/attachments', [OwnershipController::class, 'storeAttachments'])->name('attachments.store');
    Route::get('/{ownership}/attachments/{attachment}', [OwnershipController::class, 'download'])->name('attachments.download');
    Route::delete('/{ownership}/attachments/{attachment}', [OwnershipController::class, 'destroyAttachment'])->name('attachments.destroy');
});

// Owner Management
Route::get('/owners', [OwnerController::class, 'index'])->middleware('can:view owners')->name('owners.index');
Route::get('/owners/name-matches', [OwnerController::class, 'nameMatches'])->middleware('can:view owners')->name('owners.name-matches');
Route::get('/owners/franchises', [OwnerController::class, 'franchises'])->middleware('can:view owners')->name('owners.franchises');
Route::get('/owners/franchises/{franchise}/setup-options', [OwnerController::class, 'setupOptions'])
    ->middleware(['can:view owners', 'can:view franchise'])->name('owners.franchises.setup-options');
Route::get('/owners/{owner}/details', [OwnerController::class, 'details'])->middleware('can:view owners')->name('owners.details');
Route::post('/owners/{owner}/franchises', [OwnerController::class, 'assignFranchise'])->middleware('can:view owners')->name('owners.franchises.store');
Route::post('/owners', [OwnerController::class, 'store'])->middleware('can:view owners')->name('owners.store');
Route::post('/owners/{owner}', [OwnerController::class, 'update'])->middleware('can:view owners')->name('owners.update');
