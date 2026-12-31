<?php

use Illuminate\Support\Facades\Route;
use Modules\Reports\Http\Controllers\NwcReportController;
use Modules\Reports\Http\Controllers\OperationalReportController;

Route::get('/', [OperationalReportController::class, 'directory'])->name('index');
Route::prefix('nwc')->name('nwc.')->group(function () {
    Route::get('/', [NwcReportController::class, 'index'])->name('index')->middleware('permission:view-nwc-reports');
    Route::get('/financial-overview', \Modules\Reports\Http\Controllers\FinancialOverviewController::class)
        ->name('financial')->middleware('permission:view-nwc-reports');
    Route::get('/export', [NwcReportController::class, 'export'])->name('export')->middleware('permission:export-nwc-reports');
    Route::post('/share/email', [NwcReportController::class, 'shareEmail'])->name('share-email')->middleware('permission:share-nwc-reports-email');
    Route::post('/share/whatsapp', [NwcReportController::class, 'shareWhatsapp'])->name('share-whatsapp')->middleware('permission:share-nwc-reports-whatsapp');
});
Route::get('/{report}', [OperationalReportController::class, 'show'])->name('show');
Route::get('/{report}/export', [OperationalReportController::class, 'export'])->name('export');
Route::get('/{report}/customers', [OperationalReportController::class, 'customers'])->name('customers');
Route::get('/{report}/register/{kind}/create', [OperationalReportController::class, 'edit'])->name('entries.create');
Route::post('/{report}/register/{kind}', [OperationalReportController::class, 'store'])->name('entries.store');
Route::get('/{report}/register/{kind}/{id}/edit', [OperationalReportController::class, 'edit'])->whereNumber('id')->name('entries.edit');
Route::get('/{report}/register/{kind}/{id}', [OperationalReportController::class, 'entry'])->whereNumber('id')->name('entries.show');
Route::put('/{report}/register/{kind}/{id}', [OperationalReportController::class, 'store'])->whereNumber('id')->name('entries.update');
