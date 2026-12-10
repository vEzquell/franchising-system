<?php

use App\Http\Controllers\Admin\AdminViewController;
use App\Http\Controllers\Auth\AuthController;
use Illuminate\Support\Facades\Route;

// Show the sign-in page and handle login submissions.
Route::get('/', [AuthController::class, 'viewLogin'])->name('login');
Route::post('/login', [AuthController::class, 'login'])->name('login.post');

Route::middleware('auth')->group(function () {
    // Show the dashboard to users with dashboard access.
    Route::get('/dashboard', [AdminViewController::class, 'dashboard'])
        ->middleware('can:view dashboard')
        ->name('dashboard');

    // Manage user accounts, roles, and permissions.
    require __DIR__.'/access.php';

    // Manage franchises, vehicle assignments, liner links, and sticker releases.
    require __DIR__.'/franchises.php';

    // File and review transactions, download attachments, and submit or export batches.
    require __DIR__.'/transactions.php';

    // Manage owners, ownership history, and ownership documents.
    require __DIR__.'/ownership.php';

    // View, create, and update liners and their routes.
    require __DIR__.'/liners.php';

    // End the signed-in user's session.
    Route::post('/logout', [AuthController::class, 'logout'])
        ->name('logout');
});

// Generate PA PDFs and serve blank PA and sticker forms.
require __DIR__.'/pdf.php';
