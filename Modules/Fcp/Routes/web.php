<?php
use Illuminate\Support\Facades\Route;
use Modules\Fcp\Http\Controllers\FcpController;
Route::get('/', [FcpController::class,'index'])->name('index');
Route::get('/export', [FcpController::class,'export'])->name('export');
Route::get('/create', [FcpController::class,'create'])->name('create');
Route::post('/', [FcpController::class,'store'])->name('store');
Route::post('/settings', [FcpController::class,'settings'])->name('settings');
Route::get('/{id}', [FcpController::class,'show'])->whereNumber('id')->name('show');
Route::post('/{id}/paid', [FcpController::class,'paid'])->whereNumber('id')->name('paid');
Route::post('/{id}/fee', [FcpController::class,'fee'])->whereNumber('id')->name('fee');
Route::post('/{id}/reopen', [FcpController::class,'reopen'])->whereNumber('id')->name('reopen');
