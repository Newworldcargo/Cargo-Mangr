<?php

namespace Modules\Reports\Providers;

use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\Gate;
use Modules\Cargo\Services\BranchAccessService;

class ReportsServiceProvider extends ServiceProvider
{
    public function register()
    {
        $this->app->register(RouteServiceProvider::class);
    }

    public function boot()
    {
        // Keep the legacy report's view access consistent with the module's admin policy.
        Gate::before(function ($user, $ability) {
            if ($ability === 'view-nwc-reports' && app(BranchAccessService::class)->isTopAdmin($user)) {
                return true;
            }
            return null;
        });
        $this->loadViewsFrom(__DIR__.'/../Resources/views', 'reports');
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');
        $menu = view('reports::menu');
        $menu['order'] = 90;
        app('hook')->set('aside_menu', $menu, 'array');
    }
}
