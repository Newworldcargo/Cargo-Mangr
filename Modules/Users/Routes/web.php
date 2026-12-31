<?php

use Illuminate\Support\Facades\Route;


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

if (\Illuminate\Support\Facades\Schema::hasTable('translations') && check_module('localization')) {
    Route::group(
        [
            'prefix' => LaravelLocalization::setLocale(),
            'middleware' => [ 'localeSessionRedirect', 'localizationRedirect', 'localeViewPath' ]
        ], function(){
            
        Route::middleware('auth')->prefix(env('PREFIX_ADMIN', 'admin'))->group(function() {
            if (app()->environment('staging', 'testing')) {
                Route::match(['get', 'post'], 'shipment-team/float', 'FloatSettingsController@index')->name('shipment.float');
                Route::match(['get', 'post'], 'shipment-team/{team}', 'ShipmentTeamController@index')
                    ->where('team', 'partners|link-driver')->name('shipment.team');
                Route::get('mobile-applications/{id}/documents/{kind}', 'MobileApplicationController@download')
                    ->whereNumber('id')->name('users.applications.document');
                Route::get('mobile-applications', 'MobileApplicationController@index')->name('users.applications');
                Route::post('mobile-applications/{id}', 'MobileApplicationController@review')->whereNumber('id')->name('users.applications.review');
            }
            if (\App\Support\MobileRelease::accessAdmin()) {
                Route::match(['get', 'post'], 'mobile-access', 'MobileAccessController@index')->name('users.mobile-access');
                Route::post('mobile-access/{id}/{app}', 'MobileAccessController@store')
                    ->where(['id' => '[0-9]+', 'app' => 'agent|driver'])->name('users.mobile-access.store');
            }
            Route::resource('/users', 'UsersController')->parameters(['users' => 'id']);
            Route::delete('/users-multi-destroy', 'UsersController@multiDestroy')->name('users.multi-destroy');
            Route::get('/users/{id}/manage-access', 'UsersController@assignPermissionToUserView')->name('users.view-manage-access');
            Route::post('/users/{id}/manage-access', 'UsersController@assignPermissionToUser')->name('users.manage-access');
            Route::post('/users/{id}/impersonate', 'ImpersonationController@start')->name('users.impersonate');
            Route::post('/impersonation/leave', 'ImpersonationController@leave')->name('users.impersonation.leave');
        });
    });
}else{
    Route::middleware('auth')->prefix(env('PREFIX_ADMIN', 'admin'))->group(function() {
        if (app()->environment('staging', 'testing')) {
            Route::match(['get', 'post'], 'shipment-team/float', 'FloatSettingsController@index')->name('shipment.float');
            Route::match(['get', 'post'], 'shipment-team/{team}', 'ShipmentTeamController@index')
                ->where('team', 'partners|link-driver')->name('shipment.team');
            Route::get('mobile-applications/{id}/documents/{kind}', 'MobileApplicationController@download')
                ->whereNumber('id')->name('users.applications.document');
            Route::get('mobile-applications', 'MobileApplicationController@index')->name('users.applications');
            Route::post('mobile-applications/{id}', 'MobileApplicationController@review')->whereNumber('id')->name('users.applications.review');
        }
        if (\App\Support\MobileRelease::accessAdmin()) {
            Route::match(['get', 'post'], 'mobile-access', 'MobileAccessController@index')->name('users.mobile-access');
            Route::post('mobile-access/{id}/{app}', 'MobileAccessController@store')
                ->where(['id' => '[0-9]+', 'app' => 'agent|driver'])->name('users.mobile-access.store');
        }
        Route::resource('/users', 'UsersController')->parameters(['users' => 'id']);
        Route::delete('/users-multi-destroy', 'UsersController@multiDestroy')->name('users.multi-destroy');
        Route::get('/users/{id}/manage-access', 'UsersController@assignPermissionToUserView')->name('users.view-manage-access');
        Route::post('/users/{id}/manage-access', 'UsersController@assignPermissionToUser')->name('users.manage-access');
        Route::post('/users/{id}/impersonate', 'ImpersonationController@start')->name('users.impersonate');
        Route::post('/impersonation/leave', 'ImpersonationController@leave')->name('users.impersonation.leave');
    });
}
