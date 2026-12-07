<?php

namespace Modules\Zra\Providers;

use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\Route;
use Illuminate\Console\Scheduling\Schedule;

class ZraServiceProvider extends ServiceProvider
{
    public function register()
    {
        $this->mergeConfigFrom(__DIR__.'/../Config/config.php', 'zra');
    }

    public function boot()
    {
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');
        $this->loadViewsFrom(__DIR__.'/../Resources/views', 'zra');
        app('hook')->set('aside_menu_settings', view('zra::components.settings_menu'), 'array');
        if (!$this->app->routesAreCached()) {
            Route::middleware(['web', 'auth'])->prefix('admin/zra')->name('zra.')->group(__DIR__.'/../Routes/web.php');
        }
        $this->commands([\Modules\Zra\Console\DispatchSubmissions::class]);
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->command('zra:dispatch')->everyMinute()->withoutOverlapping();
        });
    }
}
