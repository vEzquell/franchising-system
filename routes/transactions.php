<?php

use App\Http\Controllers\Admin\FranchiseTransactionController;
use App\Http\Controllers\Admin\TransactionNotificationController;
use Illuminate\Support\Facades\Route;

// Transaction Management
Route::middleware('can:view transactions')->prefix('transactions')->name('transactions.')->group(function () {
    Route::get('/', [FranchiseTransactionController::class, 'index'])->name('index');
    Route::get('/franchises', [FranchiseTransactionController::class, 'franchises'])->name('franchises');
    Route::get('/franchises/{franchise}/renewal-details', [FranchiseTransactionController::class, 'renewalDetails'])->name('renewal-details');
    Route::get('/franchises/{franchise}/options', [FranchiseTransactionController::class, 'options'])->name('options');
    Route::get('/franchises/{franchise}/documents', [FranchiseTransactionController::class, 'supportingDocuments'])->name('documents.index');
    Route::post('/franchises/{franchise}/documents', [FranchiseTransactionController::class, 'saveSupportingDocument'])
        ->middleware('can:view franchise')->name('documents.store');
    Route::get('/franchises/{franchise}/documents/{attachment}', [FranchiseTransactionController::class, 'downloadSupportingDocument'])->name('documents.download');
    Route::post('/', [FranchiseTransactionController::class, 'storeSelected'])->name('store');
    Route::post('/filings', [FranchiseTransactionController::class, 'file'])->name('file');
    Route::get('/batch-report', [FranchiseTransactionController::class, 'batchReport'])->name('report.index');

    Route::patch('/batch-report/submit', [FranchiseTransactionController::class, 'submitBatch'])
        ->middleware('can:submit indorsement')->name('report.submit');
    Route::patch('/batch-report/endorse', [FranchiseTransactionController::class, 'endorseBatch'])
        ->middleware('can:submit indorsement')->name('report.endorse');

    Route::get('/batch-report/workbook', [FranchiseTransactionController::class, 'exportWorkbook'])->name('report.workbook');
    Route::get('/batch-report/{format}', [FranchiseTransactionController::class, 'exportReport'])
        ->whereIn('format', ['xlsx', 'pdf'])->name('report.export');

    // List the signed-in account's alerts and open the linked transaction.
    Route::get('/notifications', [TransactionNotificationController::class, 'index'])->name('notifications.index');
    Route::post('/notifications/read-all', [TransactionNotificationController::class, 'markAllAsRead'])->name('notifications.read-all');
    Route::post('/notifications/{notification}/open', [TransactionNotificationController::class, 'open'])
        ->whereUuid('notification')->name('notifications.open');
    Route::get('/{transaction}', [FranchiseTransactionController::class, 'show'])->name('show');
    Route::patch('/{transaction}/report-fields', [FranchiseTransactionController::class, 'updateReportFields'])
        ->middleware('can:process transactions')->name('report-fields.update');
    Route::patch('/{transaction}/status', [FranchiseTransactionController::class, 'updateStatus'])
        ->middleware('can:process transactions')->name('status.update');
    Route::patch('/{transaction}/approve', [FranchiseTransactionController::class, 'approve'])
        ->middleware('can:process transactions')->name('approve');
    Route::post('/{transaction}/corrections', [FranchiseTransactionController::class, 'resubmitCorrection'])->name('corrections.resubmit');
    Route::get('/{transaction}/attachments/{attachment}', [FranchiseTransactionController::class, 'download'])->name('attachments.download');
});
