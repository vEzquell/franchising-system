<?php

use App\Http\Controllers\PDF\BlankPA;
use App\Http\Controllers\PDF\FranchiseCertificate;
use App\Http\Controllers\PDF\PA;
use App\Http\Controllers\PDF\stickerForm;
use Illuminate\Support\Facades\Route;

Route::middleware('auth')->group(function () {
    Route::get('/pa/{franchise}', [PA::class, 'generatepa'])
        ->middleware(['auth', 'can:view franchise'])
        ->name('pa');

    Route::get('/transactions/{transaction}/pa', [PA::class, 'forTransaction'])
        ->middleware(['auth', 'can:view transactions', 'can:view franchise'])
        ->name('transactions.pa');

});

Route::get('/blankPA', [BlankPA::class, 'generatepa']);
Route::get('/stickerForm', [stickerForm::class, 'generateSF'])->name('view.stickerform');
Route::get('/franchise-certificate', [FranchiseCertificate::class, 'franchise'])->name('view.franchiseCertificate');
