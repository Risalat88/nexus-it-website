<?php

namespace App\Providers;

use App\Contracts\MfsGateway;
use App\Services\Payments\OfficialApiGateway;
use App\Services\Payments\TrxIdGateway;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(MfsGateway::class, fn ($app) => $app->make(
            config('payments.mfs_mode') === 'official_api' ? OfficialApiGateway::class : TrxIdGateway::class
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
