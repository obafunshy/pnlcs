<?php

namespace Modules\Gateways\Flutterwave;

use Illuminate\Support\ServiceProvider;

class FlutterwaveServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/config/pilot.php', 'cowebplus_flutterwave');
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/routes.php');
        $this->loadMigrationsFrom(__DIR__.'/migrations');
        $this->loadViewsFrom(__DIR__.'/views', 'cowebplus-flutterwave');

        if ($this->app->runningInConsole()) {
            $this->commands([ReconcileFlutterwaveCommand::class]);
        }
    }
}
