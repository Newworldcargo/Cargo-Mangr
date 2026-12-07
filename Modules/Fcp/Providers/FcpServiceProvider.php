<?php
namespace Modules\Fcp\Providers;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\Route;
class FcpServiceProvider extends ServiceProvider
{
    public function boot()
    {
        $this->loadViewsFrom(__DIR__.'/../Resources/views', 'fcp');
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');
        if (!$this->app->routesAreCached()) {
            Route::middleware(['web', 'auth'])->prefix('fcp')->name('fcp.')->group(__DIR__.'/../Routes/web.php');
            Route::middleware('throttle:60,1')->get('api/fcp/rate', [\Modules\Fcp\Http\Controllers\FcpController::class, 'publicRate']);
        }
        $menu = view('fcp::menu');
        $menu['order'] = 11.6;
        app('hook')->set('aside_menu', $menu, 'array');
    }

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../Config/fcp.php', 'fcp');
    }
}
