<?php

use App\Services\InventoryQuotaService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

// Driven by ONE cPanel cron line (deploy/shared-hosting/cron.txt): * * * * * php artisan schedule:run
// No Supervisor/daemons: each run is short and exits.

Schedule::call(fn () => DB::table('system_status')->upsert(
    [['key' => 'cron_heartbeat_at', 'value' => now()->toIso8601String(), 'updated_at' => now()]], ['key'], ['value', 'updated_at'],
))->name('cron-heartbeat')->everyMinute();

// SMS OTP/alerts and FCM pushes are queued jobs on the MariaDB `jobs` table; drain them, exit before the next minute.
Schedule::command('queue:work database --stop-when-empty --max-time=50 --tries=3 --backoff=10')
    ->everyMinute()->withoutOverlapping(2);

Schedule::call(fn () => app(InventoryQuotaService::class)->releaseExpiredLocks())
    ->name('release-quota-locks')->everyMinute()->withoutOverlapping(2);

Schedule::command('restaurant:morning-prep')->dailyAt('05:30')->withoutOverlapping();
Schedule::command('gps:prune --days=7')->dailyAt('02:30')->withoutOverlapping();
Schedule::command('backup:database')->dailyAt('03:15')->withoutOverlapping(120);

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');
