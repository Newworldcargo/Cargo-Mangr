<?php

use Illuminate\Support\Facades\Route;

Route::prefix('v1/mobile')->middleware('throttle:90,1,mobile-operations')->group(function () {
    Route::get('{role}/conversations/{assignment?}', 'Api\MobileOperationsController@conversations')
        ->where(['role' => 'customer|agent|driver', 'assignment' => '[1-9][0-9]{0,17}']);
    Route::post('{role}/conversations/{assignment}/read', 'Api\MobileOperationsController@conversations')
        ->where(['role' => 'customer|agent|driver', 'assignment' => '[1-9][0-9]{0,17}']);
    Route::post('{role}/conversations/{assignment}', 'Api\MobileOperationsController@conversations')
        ->where(['role' => 'customer|agent|driver', 'assignment' => '[1-9][0-9]{0,17}'])
        ->middleware('throttle:20,1,mobile-conversation');
    Route::post('customer/assignments/{assignment}/location/{operation}', 'Api\MobileOperationsController@customerLocation')
        ->where(['assignment' => '[1-9][0-9]{0,17}', 'operation' => 'request|read']);
    Route::post('customer/nearby-areas', 'Api\MobileOperationsController@nearbyAreas');
    Route::get('customer/dashboard', 'Api\MobileOperationsController@customerDashboard');
    Route::get('customer/assignments/{assignment}/confirmation', 'Api\MobileOperationsController@confirmation')
        ->where('assignment', '[1-9][0-9]{0,17}');
    Route::post('customer/assignments/{assignment}/rating', 'Api\MobileOperationsController@rateRider')
        ->where('assignment', '[1-9][0-9]{0,17}');
    Route::post('customer/assignments/{assignment}/confirm', 'Api\MobileOperationsController@confirm')
        ->where('assignment', '[1-9][0-9]{0,17}');
    Route::prefix('{role}')->where(['role' => 'agent|driver', 'assignment' => '[1-9][0-9]{0,17}'])->group(function () {
        Route::post('assignments/{assignment}/location/reply', 'Api\MobileOperationsController@locationReply');
        Route::get('current-stop', 'Api\MobileOperationsController@currentStop');
        Route::post('current-stop/{operation}', 'Api\MobileOperationsController@changeStop')->where('operation', 'start|end');
        Route::get('wallet', 'Api\OperatorWalletController@show');
        Route::post('wallet/purchases', 'Api\OperatorWalletController@purchase')->middleware('throttle:5,1,float-purchase');
        Route::post('wallet/purchases/{id}/verify', 'Api\OperatorWalletController@verify')->whereUuid('id')->middleware('throttle:15,1,float-status');
        Route::get('dashboard', 'Api\MobileOperationsController@dashboard');
        Route::put('availability', 'Api\MobileOperationsController@availability');
        Route::get('matching/capability', 'Api\MobileOperationsController@matchingCapability');
        Route::post('matching/consent/{operation}', 'Api\MobileOperationsController@matchingConsent')->where('operation','start|end');
        Route::post('matching/check-in', 'Api\MobileOperationsController@matchingCheckIn');
        Route::post('activity/read', 'Api\MobileOperationsController@acknowledge');
        Route::get('activity', 'Api\MobileOperationsController@activity');
        Route::get('assignments', 'Api\MobileOperationsController@assignments');
        Route::post('assignments/{assignment}/scan', 'Api\MobileOperationsController@scan');
        Route::post('assignments/{assignment}/incidents', 'Api\MobileOperationsController@incident');
        Route::post('assignments/{assignment}/actions', 'Api\MobileOperationsController@act');
    });
});

Route::post('v1/mobile/{role}/realtime/token', 'Api\MobileOperationsController@ticket')
    ->where('role', 'customer|agent|driver')->withoutMiddleware('throttle:api')
    ->middleware('throttle:60,1,mobile-ticket-edge');

// Location traffic has its own coarse IP limit and authenticated budgets in Redis.
Route::prefix('v1/mobile')->withoutMiddleware('throttle:api')->middleware('throttle:nwc-live-edge')
    ->where(['assignment' => '[1-9][0-9]{0,17}'])->group(function () {
        Route::post('customer/assignments/{assignment}/location/live/{operation}', 'Api\MobileOperationsController@customerLocation')
            ->where('operation', 'watch|snapshot|unwatch');
        Route::post('{role}/assignments/{assignment}/location/live/{operation}', 'Api\MobileOperationsController@liveLocation')
            ->where(['role' => 'agent|driver', 'operation' => 'start|renew|update|end']);
    });
