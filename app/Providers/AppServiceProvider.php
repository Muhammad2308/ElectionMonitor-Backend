<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     *
     * Election event listeners (App\Listeners\Notify*) are auto-discovered
     * by the framework, so no manual binding is needed here.
     */
    public function boot(): void
    {
        //
    }
}
