<?php

use App\Services\InventoryQuotaService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

// cPanel Cron: * * * * * php artisan schedule:run
Schedule::call(fn () => app(InventoryQuotaService::class)->releaseExpiredLocks())->name('release-quota-locks')->everyMinute()->withoutOverlapping();

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');
