<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| is assigned the "api" middleware group. Enjoy building your API!
|
*/
// Get Google Map Settings Api Route
Route::get('checkGoogleMap', 'Api\GoogleSettingsController@googleMapSettings');


Route::get('/search-shipments', 'Api\ShipmentController@search')->name('search.shipments');
Route::post('/submit-shipments', 'Api\ConsignmentController@addShipmentsToConsignment')
    ->middleware(['web', 'auth'])
    ->name('submit.shipments');
Route::get('/search-consignments', 'Api\ConsignmentController@searchConsignments');
Route::post('consignments/{consignmentId}/remove-shipment/{shipmentId}', 'Api\ConsignmentController@removeShipmentFromConsignment')
    ->middleware(['web', 'auth'])
    ->name('consignments.remove-shipment');
Route::get('get-current-stage', [App\Http\Controllers\ConsignmentController::class, 'getCurrentStage']);


// 🚚 CONSIGNMENT & PARCELS SYNC
Route::post('/warehouse/consignments/{consignment}/receipts', [App\Http\Controllers\Api\WarehouseReceiptController::class, 'store'])
    ->whereNumber('consignment');
Route::post('/warehouse/payment-verification', [App\Http\Controllers\Api\WarehousePaymentController::class, 'verify']);
Route::post('/warehouse/storage-payments', [App\Http\Controllers\Api\WarehousePaymentController::class, 'storagePayments']);
Route::get('/consignments/all', 'Api\ConsignmentController@getAllConsignments');
Route::get('/consignments/{consignment_id}/shipments', [App\Http\Controllers\Api\ConsignmentController::class, 'getShipmentsWithPackages'])->name('consignments.shipments');
Route::get('/consignments/{consignment_id}', [App\Http\Controllers\Api\ConsignmentController::class, 'getConsignmentWithParcels'])->name('consignment.details');
Route::get('/parcels/{tracking_number}', 'Api\ShipmentController@getParcelByTrackingNumber');
Route::get('/parcels/status/{status}', 'Api\ShipmentController@getParcelsByStatus');


// Change updated-since from GET to POST
Route::post('/parcels/updated-since', 'Api\ShipmentController@getParcelsUpdatedSince');


// 📥 PARCEL RECEIPT & DISPATCH CONFIRMATIONS
Route::post('/parcels/received-confirmation', [App\Http\Controllers\Api\ShipmentController::class, 'receivedConfirmation']);
Route::post('/parcels/dispatch-confirmation', [App\Http\Controllers\Api\ShipmentController::class, 'dispatchConfirmation']);


// 💸 INVOICING & CUSTOMER REFERENCE
Route::get('/invoices/{tracking_number}', [App\Http\Controllers\Api\ShipmentController::class, 'getInvoiceByTrackingNumber']);
Route::get('/customers/{customer_id}', [App\Http\Controllers\Api\ShipmentController::class, 'getCustomerById']);


// ⚠️ ISSUE FLAGGING
Route::post('/parcels/flag', [App\Http\Controllers\Api\ShipmentController::class, 'flagParcel']);


// 🔄 RECONCILIATION
Route::post('/reconcile', [App\Http\Controllers\Api\ShipmentController::class, 'reconcile']);


// 📊 ADMIN DASHBOARDS / BULK SYNC SUPPORT
Route::get('/consignments/latest', [App\Http\Controllers\Api\ConsignmentController::class, 'getLatestConsignments']);
Route::post('/parcels/unsynced', [App\Http\Controllers\Api\ShipmentController::class, 'getUnsyncedParcels']);

// Payment APIs
Route::post('/mark-as-paid', [\Modules\Cargo\Http\Controllers\ShipmentController::class, 'markAsPaid'])
    ->middleware(['web', 'auth'])
    ->name('api.mark-as-paid');
Route::post('/refund-payment', [\Modules\Cargo\Http\Controllers\ShipmentController::class, 'refundPayment'])
    ->middleware(['web', 'auth'])
    ->name('api.refund-payment');

// Keep the VPS-specific driver login independent of these preview sessions.
if (app()->environment('staging', 'testing')) {
    require __DIR__.'/mobile-operations.php';
    Route::prefix('v1/mobile/{role}/auth')->where(['role' => 'customer|agent|driver'])->group(function () {
        Route::get('google', 'Api\MobileGoogleController@challenge')->middleware('throttle:15,1,mobile-google-start');
        Route::post('google', 'Api\MobileGoogleController@login')->middleware('throttle:5,1,mobile-google-login');
    });
    Route::get('v1/mobile/driver/deliveries/{shipment}', 'Api\MobileDriverDeliveryController@show')
        ->where('shipment', '[1-9][0-9]{0,17}')->middleware('throttle:60,1,driver-delivery');
    Route::prefix('v1/mobile/{role}/onboarding')->where(['role' => 'agent|driver'])->group(function () {
        Route::post('session', 'Api\MobileApplicationController@session')->middleware('throttle:5,1,application-session');
        Route::post('register', 'Api\MobileApplicationController@register')->middleware('throttle:5,1,application-register');
        Route::post('email/{step}', 'Api\MobileApplicationController@email')
            ->where('step', 'send|check')->middleware('throttle:10,10,application-email');
        Route::post('phone/{step}', 'Api\MobileApplicationController@phone')
            ->where('step', 'send|check')->middleware('throttle:10,10,application-phone');
        Route::match(['post', 'delete'], 'documents', 'Api\MobileApplicationController@application')
            ->middleware('throttle:15,1,application-documents')->name('mobile.application.documents');
        Route::delete('session', 'Api\MobileApplicationController@application');
        Route::match(['get', 'put'], 'application', 'Api\MobileApplicationController@application');
    });
}
if (\App\Support\MobileRelease::sessions()) {
    Route::prefix('v1/mobile/{role}/auth')->where(['role' => 'agent|driver'])->group(function () {
        Route::post('login', 'Api\MobileStagingController@login')->middleware('throttle:5,1,mobile-login');
        if (app()->environment('staging', 'testing')) {
            Route::post('password/forgot', 'Api\MobileStagingController@forgot')->middleware('throttle:5,10,mobile-forgot');
            Route::post('password/reset', 'Api\MobileStagingController@reset')->middleware('throttle:10,10,mobile-reset');
        }
        Route::get('me', 'Api\MobileStagingController@me');
        Route::post('logout', 'Api\MobileStagingController@logout');
    });
}

// Production read pilot. Keep the staging route set and all mutations separate.
if (\App\Support\MobileRelease::operatorReads()) {
    Route::prefix('v1/mobile/{role}')->where(['role'=>'agent|driver'])
        ->middleware('throttle:90,1,mobile-operations')->group(function () {
            Route::get('dashboard', 'Api\MobileOperationsController@dashboard');
            Route::get('assignments', 'Api\MobileOperationsController@assignments');
            Route::get('activity', 'Api\MobileOperationsController@activity');
            Route::get('wallet', 'Api\OperatorWalletController@show');
        });
}
