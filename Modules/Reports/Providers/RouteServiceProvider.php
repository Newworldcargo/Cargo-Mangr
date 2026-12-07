<?php

namespace Modules\Reports\Providers;

use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Support\Facades\Route;

class RouteServiceProvider extends ServiceProvider
{
    public function map()
    {
        Route::middleware(['web', 'auth'])->prefix('reports')->name('reports.')
            ->group(__DIR__.'/../Routes/web.php');
    }
}
