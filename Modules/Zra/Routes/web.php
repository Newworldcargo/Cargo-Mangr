<?php

use Illuminate\Support\Facades\Route;
use Modules\Zra\Http\Controllers\AdminController;

// Provider supplies web/auth middleware, admin/zra prefix and zra. name prefix.
Route::get('/', [AdminController::class, 'index'])->name('index');
Route::get('/evidence', [AdminController::class, 'evidence'])->name('evidence');
Route::post('/prepare', [AdminController::class, 'prepare'])->name('prepare');
Route::get('/setup', [AdminController::class, 'setup'])->name('setup');
Route::post('/devices', [AdminController::class, 'storeDevice'])->name('devices.store');
Route::post('/devices/{device}/initialize', [AdminController::class, 'initialize'])->whereNumber('device')->name('devices.initialize');
Route::post('/devices/{device}/synchronize/{dataset}', [AdminController::class, 'synchronize'])->whereNumber('device')->where('dataset', 'codes|classifications')->name('devices.synchronize');
Route::post('/submissions/{submission}/reconcile', [AdminController::class, 'reconcile'])->whereNumber('submission')->name('submissions.reconcile');
Route::post('/submissions/{submission}/retry', [AdminController::class, 'retry'])->whereNumber('submission')->name('submissions.retry');

Route::get('/documents/{document}', [AdminController::class, 'show'])->whereNumber('document')->name('documents.show');
Route::post('/documents/{document}/enqueue', [AdminController::class, 'enqueue'])->whereNumber('document')->name('documents.enqueue');
Route::post('/documents/{document}/credits', [AdminController::class, 'credit'])->whereNumber('document')->name('documents.credit');
Route::post('/documents/{document}/cancel-credit', [AdminController::class, 'cancelCredit'])->whereNumber('document')->name('documents.cancel-credit');
