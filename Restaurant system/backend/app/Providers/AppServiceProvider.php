<?php

namespace App\Providers;

use App\Contracts\MfsGateway;
use App\Services\Payments\OfficialApiGateway;
use App\Services\Payments\TrxIdGateway;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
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
        // Here, not in routes/api.php: route:cache skips route files, which would leave the DCC routes without their limiter.
        RateLimiter::for('dcc', fn (Request $r) => Limit::perMinute($r->isMethod('GET') ? 30 : 10)->by($r->method().'|'.$r->header('X-DCC-Key-Id').'|'.$r->ip()));
    }
}
