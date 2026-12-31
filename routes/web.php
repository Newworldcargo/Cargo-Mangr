<?php

use App\Http\Controllers\Admin\ConsignmentController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Mcamara\LaravelLocalization\Facades\LaravelLocalization;
use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\OTPVerificationController;
use App\Http\Controllers\Auth\SocialAuthController;
use App\Http\Controllers\Auth\TwoFactorAuthController;
use Modules\Cargo\Http\Controllers\ClientController;
use Modules\Cargo\Http\Controllers\ShipmentController;
// use App\Http\Controllers\ConsignmentController;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Response;
use App\Http\Controllers\TrackingStageController;
use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\ConsignmentImportController;
use App\Http\Controllers\PendingParcelContactController;
/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| contains the "web" middleware group. Now create something great!
|
*/

// Admin routes
require __DIR__ . '/admin.php';
// STANDARD LOGIN ROUTES
Route::get('/signin', [AuthenticatedSessionController::class, 'main'])
    ->middleware('guest')
    ->name('signin');
// REGISTRATION VERIFICATION ROUTES
// Route::get('/one-time-password-verification-otp', [OTPVerificationController::class, 'index'])
// ->name('verify.otp');
// Route::middleware(['auth'])->group(function () {
Route::get('/verify-otp', [OTPVerificationController::class, 'index'])->name('verify.otp');
Route::post('/verify-otp', [OTPVerificationController::class, 'verifyOtp'])->name('otp.verify');
Route::post('/resend-otp', [OTPVerificationController::class, 'resendOtp'])->name('otp.resend');
// });

// SOCIAL LOGIN ROUTES
Route::get('/auth/{provider}', [SocialAuthController::class, 'redirectToProvider'])->name('social.login');
Route::get('/auth/{provider}/callback', [SocialAuthController::class, 'handleProviderCallback']);

Route::get('/2fa/verify', [TwoFactorAuthController::class, 'showVerifyForm'])->name('2fa.verify');
Route::post('/2fa/verify', [TwoFactorAuthController::class, 'verify'])->name('2fa.verify.post');

Route::post('/2fa/enable', [TwoFactorAuthController::class, 'enable'])->name('2fa.enable');
Route::delete('/2fa/disable', [TwoFactorAuthController::class, 'disable'])->name('2fa.disable');
Route::post('/2fa/regenerate', [TwoFactorAuthController::class, 'regenerate'])->name('2fa.regenerate');


// Claim Accounts Routes - Guest only
Route::get('/clients/claim-accounts', fn () => redirect()->away('https://app.newworldcargo.com/recover-account'))
    ->name('clients.claim-accounts')
    ->middleware('guest');
Route::post('/clients/process-claim', fn () => redirect()->away('https://app.newworldcargo.com/recover-account'))
    ->name('clients.process-claim')
    ->middleware('guest');


Route::get('/', 'HomeController@index')->name('home');
Route::get('/about-us', 'AboutUsController@index')->name('about-us');
Route::get('/our-services', 'ServicesController@index')->name('services');
Route::get('/contact-us', 'ContactUsController@index')->name('contact-us');
Route::get('/frequently-asked-questions', 'FAQController@index')->name('faq');
Route::get('/global-network', 'GlobalNetworkController@index')->name('network');
Route::get('/privacy-notice', 'PrivacyNoticeController@index')->name('privacy');
Route::get('/terms-of-use', 'TermsOfUseController@index')->name('terms');
Route::get('/fraud-awareness', 'FraudAwarenessController@index')->name('fraud');
Route::post('contact', 'Api\ContactUsController@sendContact')->name('contact.store');

Route::middleware(['auth'])->group(function () {
    Route::get('/customer-account-recovery', [\App\Http\Controllers\AccountRecoveryReviewController::class, 'index'])->name('account-recovery.index');
    Route::post('/customer-account-recovery/{reference}', [\App\Http\Controllers\AccountRecoveryReviewController::class, 'update'])->name('account-recovery.update');
    Route::post('/shipment-mark-as-paid', [ShipmentController::class, 'markAsPaid'])->name('shipments.mark-as-paid');
    Route::post('/shipment-storage-payment/{shipment}', [\App\Http\Controllers\ShipmentStoragePaymentController::class, 'store'])
        ->whereNumber('shipment')->name('shipments.storage-payment.store');
    Route::get('/shipment-online-payment/{shipment}', [\Modules\Cargo\Http\Controllers\StaffOnlinePaymentController::class, 'status'])->whereNumber('shipment')->name('shipments.online-payment.status');
    Route::post('/shipment-online-payment/{shipment}', [\Modules\Cargo\Http\Controllers\StaffOnlinePaymentController::class, 'store'])->whereNumber('shipment')->middleware('throttle:10,1')->name('shipments.online-payment.store');
    Route::post('/shipment-online-payment/{shipment}/cash-override', [\Modules\Cargo\Http\Controllers\StaffOnlinePaymentController::class, 'cashOverride'])->whereNumber('shipment')->middleware('throttle:10,1')->name('shipments.online-payment.cash-override');
    Route::get('/consignments/warehouse-status-feed', [\App\Http\Controllers\ConsignmentController::class, 'warehouseStatusFeed'])->name('consignments.warehouse-status-feed');
    Route::get('/consignment', 'ConsignmentController@index')->name('consignment.index');
    Route::get('/create-consignment', 'ConsignmentController@create')->name('consignment.create');
    Route::post('/consignment', 'ConsignmentController@store')->name('consignment.store');
    Route::put('/consignment/{consignment}', 'ConsignmentController@update')->name('consignment.update');
    Route::get('/consignment-details/{id}', 'ConsignmentController@show')->name('consignment.show');
    Route::get('/consignment/{id}', 'ConsignmentController@edit')->name('consignment.edit');
    Route::delete('/consignment/{id}', 'ConsignmentController@destroy')->name('consignment.destroy');
    Route::get('/consignments/{consignment}/pending-parcels', [PendingParcelContactController::class, 'index'])->whereNumber('consignment')->name('consignments.pending-parcels');
    Route::post('/consignments/{consignment}/pending-parcels', [PendingParcelContactController::class, 'store'])->whereNumber('consignment')->name('consignments.pending-parcels.store');
    Route::post('/consignments/{consignment}/pending-parcels/{shipment}/contact', [PendingParcelContactController::class, 'contact'])->whereNumber('consignment')->whereNumber('shipment')->name('consignments.pending-parcels.contact');
    Route::post('/consignments/imports/{uuid}/pending-contacts', [ConsignmentImportController::class, 'pendingContacts'])->name('consignment.import.pending-contacts');
    Route::post('/consignments/import', [ConsignmentImportController::class, 'upload'])->name('consignment.import');
    Route::get('/consignments/imports/{uuid}/preview', [ConsignmentImportController::class, 'preview'])->name('consignment.import.preview');
    Route::get('/consignments/imports/{uuid}/customers', [ConsignmentImportController::class, 'searchCustomers'])->name('consignment.import.customers');
    Route::post('/consignments/imports/{uuid}/rows/{rowId}/customer', [ConsignmentImportController::class, 'selectCustomer'])->whereNumber('rowId')->name('consignment.import.customer.select');
    Route::post('/consignments/imports/{uuid}/preview', [ConsignmentImportController::class, 'updatePreview'])->name('consignment.import.preview.update');
    Route::post('/consignments/imports/{uuid}/confirm', [ConsignmentImportController::class, 'confirm'])->name('consignment.import.confirm');
    Route::post('/consignments/imports/{uuid}/remove-rows', [ConsignmentImportController::class, 'removeImportedRows'])->name('consignment.import.rows.remove');
    Route::post('/consignments/imports/{uuid}/remove-rows', [ConsignmentImportController::class, 'removeImportedRows'])->name('consignment.import.rows.remove');
    Route::post('/consignments/export', 'ConsignmentController@export')->name('consignment.export');
    Route::get('/consignment/{id}/tracker', 'ConsignmentController@editTracker')->name('consignment.tracker.edit');
    Route::patch('/consignment/tracker/update/{id}', 'ConsignmentController@updateTracker')->name('consignment.tracker.update');
    Route::post('/consignment/bulk-delete', 'ConsignmentController@bulkDelete')->name('consignment.bulkDelete');
    Route::post('/currency/update-rates', 'CurrencyExchangeController@updateRates')->middleware('can:edit-exchange-rates')->name('currency.update_rates');
    Route::get('/twilio-settings', 'TwilioSettingController@index')->name('twilio.settings');
    Route::post('/twilio-setting', 'TwilioSettingController@store')->name('twilio.settings.store');
    Route::get('/messaging', 'MessagingController@index')->name('messaging.index');
    Route::post('/messaging/settings', 'MessagingController@store')->name('messaging.settings');
    Route::post('/messaging/campaigns', 'MessagingController@campaign')->name('messaging.campaign');
    Route::post('/currency/delete', 'CurrencyExchangeController@reset')->middleware('can:reset-exchange-rates')->name('currency-reset');

    Route::get('/transactions', 'TransxnController@index')->name('transxn.index');


    // Tracking Stages Routes
    Route::get('/tracking-stages', [TrackingStageController::class, 'index'])->name('tracking-stages.index');
    Route::get('/tracking-stages/create', [TrackingStageController::class, 'create'])->name('tracking-stages.create');
    Route::post('/tracking-stages', [TrackingStageController::class, 'store'])->name('tracking-stages.store');
    Route::get('/tracking-stages/{trackingStage}/edit', [TrackingStageController::class, 'edit'])->name('tracking-stages.edit');
    Route::put('/tracking-stages/{trackingStage}', [TrackingStageController::class, 'update'])->name('tracking-stages.update');
    Route::delete('/tracking-stages/{trackingStage}', [TrackingStageController::class, 'destroy'])->name('tracking-stages.destroy');

    // API Routes for tracking stages
    Route::get('/api/tracking-stages', [TrackingStageController::class, 'apiIndex']);

    Route::get('shipments/overview', [ShipmentController::class, 'overview'])->name('shipments.overview');
    Route::get('/audit-logs', [AuditLogController::class, 'index'])->name('audit-logs.index');
});

// if (\Illuminate\Support\Facades\Schema::hasTable('translations') && check_module('localization')) {
//     Route::group(
//         [
//             'prefix' => LaravelLocalization::setLocale(),
//             'middleware' => [ 'localeSessionRedirect', 'localizationRedirect', 'localeViewPath' ]
//         ], function(){

//         // home
//         Route::get('/', 'HomeController@index')->name('home');
//         Route::get('/about-us', 'AboutUsController@index')->name('about-us');
//         Route::get('/our-services', 'ServicesController@index')->name('services');
//         Route::get('/contact-us', 'ContactUsController@index')->name('contact-us');
//         Route::get('/frequently-asked-questions', 'FAQController@index')->name('faq');

//         // if(env('DEMO_MODE') == 'On'){
//         //     Route::get('/theme', 'HomeController@index')->name('theme.demo.home');
//         // }

//         Route::get('/link-storage', function () {
//             Artisan::call('storage:link');
//         });
//     });
//     Route::mediaLibrary();
// }else{
//     // home
//     Route::get('/', 'HomeController@index')->name('home');
//     if(env('DEMO_MODE') == 'On'){
//         Route::get('/theme', 'HomeController@index')->name('theme.demo.home');
//     }

//     Route::get('/link-storage', function () {
//         Artisan::call('storage:link');
//     });
//     Route::mediaLibrary();
// }

if (app()->environment('staging', 'testing')) {
    Route::post('api/v1/mobile/dispatch/assignments/{assignment}/location/{operation}',
        [\App\Http\Controllers\Api\MobileOperationsController::class, 'dispatchLocation'])
        ->middleware(['auth', 'throttle:30,1,dispatch-location'])
        ->where(['assignment' => '[1-9][0-9]{0,17}', 'operation' => 'ticket|request|read']);
    Route::post('api/v1/mobile/dispatch/assignments/{assignment}/location/live/{operation}',
        [\App\Http\Controllers\Api\MobileOperationsController::class, 'dispatchLocation'])
        ->middleware(['auth', 'throttle:nwc-live-edge'])
        ->where(['assignment' => '[1-9][0-9]{0,17}', 'operation' => 'watch|snapshot|unwatch']);
}
