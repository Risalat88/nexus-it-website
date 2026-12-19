<?php

namespace App\Http\Controllers;

use App\Http\Middleware\VerifyDccSignature;
use App\Models\Order;
use App\Models\Payment;
use App\Services\InventoryQuotaService;
use App\Services\RestaurantLedgerService;
use App\Services\RiderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Developer Diagnostics PC: read-only health plus a strict whitelist of repairs. Nothing here can touch money or the ledger. */
class DccController extends Controller
{
    public const REPAIRS = ['retry_failed_jobs', 'release_expired_locks', 'redispatch_order', 'reset_frozen_timer', 'run_hosting_check', 'clear_cache', 'run_migrations'];

    public function health(): JsonResponse
    {
        $status = DB::table('system_status')->pluck('value', 'key');
        $at = fn (?string $v) => $v ? Carbon::parse($v) : null;
        $heartbeat = $at($status['cron_heartbeat_at'] ?? null);
        $backup = $at($status['last_verified_backup_at'] ?? null);
        $trxid = config('payments.mfs_mode') === 'trxid';
        $month = now()->format('Y-m');
        $oldestJob = DB::table('jobs')->min('available_at');
        $latestPing = DB::table('order_gps_latest')->max('updated_at');
        $onRoad = DB::table('orders')->where('status', 'out_for_delivery');
        $migrator = app('migrator');
        $ran = $migrator->getRepository()->repositoryExists() ? $migrator->getRepository()->getRan() : [];

        return response()->json([
            'server_time' => now()->toIso8601String(),
            'app_name' => config('app.name'),
            'setup_type' => config('system.setup_type'),
            'verticals' => array_values(config('system.active_verticals')),
            'mfs_mode' => config('payments.mfs_mode'),
            'versions' => ['php' => PHP_VERSION, 'laravel' => app()->version()],
            'cron' => ['heartbeat_at' => $heartbeat?->toIso8601String(), 'lag_s' => $heartbeat ? (int) $heartbeat->diffInSeconds(now()) : null],
            'backup' => [
                'verified_at' => $backup?->toIso8601String(), 'age_h' => $backup ? round($backup->diffInMinutes(now()) / 60, 1) : null,
                'sha256' => $status['last_verified_backup_sha256'] ?? null,
                'last_run' => DB::table('backup_runs')->orderByDesc('id')->first(['status', 'started_at', 'error']),
            ],
            'queue' => [
                'pending' => DB::table('jobs')->count(),
                'oldest_wait_s' => $oldestJob ? max(0, time() - (int) $oldestJob) : 0,
                'failed' => DB::table('failed_jobs')->count(),
            ],
            'trxid_queue' => $trxid ? Payment::whereIn('status', ['pending', 'auto_matched'])->whereNotNull('trx_id')->count() : null,
            'sims' => $trxid ? DB::table('mfs_personal_sims')->get()->map(fn ($s) => [
                'provider' => $s->provider, 'number' => substr($s->number, 0, 3).'•••••'.substr($s->number, -3), 'is_active' => (bool) $s->is_active,
                'used' => $s->usage_month === $month ? (float) $s->month_used : 0.0, 'cap' => (float) $s->monthly_cap,
            ]) : [],
            'gps' => [
                'on_road' => (clone $onRoad)->count(),
                'stale' => (clone $onRoad)->whereNotExists(fn ($q) => $q->from('order_gps_latest')->whereColumn('order_gps_latest.order_id', 'orders.id')
                    ->where('order_gps_latest.updated_at', '>=', now()->subMinutes(2)))->count(),
                'orphans' => DB::table('order_gps_latest')->join('orders', 'orders.id', '=', 'order_gps_latest.order_id')->where('orders.status', '!=', 'out_for_delivery')->count(),
                'last_ping_age_s' => $latestPing ? (int) Carbon::parse($latestPing)->diffInSeconds(now()) : null,
            ],
            'alarms' => DB::table('stock_alarms')->where('stock_alarms.status', 'open')
                ->leftJoin('raw_ingredients', 'raw_ingredients.id', '=', 'stock_alarms.raw_ingredient_id')
                ->leftJoin('daily_quotas', 'daily_quotas.id', '=', 'stock_alarms.daily_quota_id')
                ->leftJoin('menu_items', 'menu_items.id', '=', 'daily_quotas.menu_item_id')
                ->orderByRaw("CASE stock_alarms.tier WHEN 'red' THEN 0 ELSE 1 END")->limit(20)
                ->get(['stock_alarms.id', 'stock_alarms.tier', 'stock_alarms.triggered_at', DB::raw('COALESCE(raw_ingredients.name, menu_items.name) AS item')]),
            'stuck_orders' => Order::whereIn('status', ['accepted', 'preparing', 'ready_for_pickup'])->whereNotNull('rider_profile_id')
                ->join('rider_profiles', 'rider_profiles.id', '=', 'orders.rider_profile_id')
                ->where(fn ($q) => $q->where('rider_profiles.is_online', false)->orWhere(fn ($q) => $q->where('orders.status', 'ready_for_pickup')->where('orders.ready_at', '<', now()->subMinutes(15))))
                ->limit(20)->get(['orders.id', 'orders.status', 'orders.ready_at', 'rider_profiles.is_online AS rider_online']),
            'locks' => [
                'expired' => DB::table('quota_locks')->where('expires_at', '<', now())->count(),
                'active' => DB::table('quota_locks')->where('expires_at', '>=', now())->count(),
            ],
            // Re-hashing the whole chain is heavy for shared hosting: at most every 5 minutes.
            'ledger' => Cache::remember('dcc:ledger', 300, fn () => [
                'chain_ok' => app(RestaurantLedgerService::class)->verifyChain(), 'entries' => DB::table('journal_entries')->count(), 'checked_at' => now()->toIso8601String(),
                'dcc_audit_ok' => VerifyDccSignature::verifyChain(),
            ]),
            'bt_printers' => DB::table('system_status')->where('key', 'like', 'bt_printer:%')->get()
                ->map(fn ($r) => ['app' => Str::after($r->key, 'bt_printer:'), 'status' => $r->value, 'age_s' => (int) Carbon::parse($r->updated_at)->diffInSeconds(now())]),
            'migrations' => ['pending' => count(array_diff(array_keys($migrator->getMigrationFiles([database_path('migrations')])), $ran))],
            'apps' => [
                'min_version' => config('system.min_app_version'),
                'seen' => DB::table('system_status')->where('key', 'like', 'app_version:%')->get()
                    ->map(fn ($r) => ['flavor' => Str::after($r->key, 'app_version:'), 'version' => $r->value, 'seen_at' => Carbon::parse($r->updated_at)->toIso8601String()]),
            ],
            'desk' => config('system.setup_type') !== 'hybrid' ? [] : DB::table('personal_access_tokens')->where('name', 'like', 'client-pc:%')
                ->where('last_used_at', '>=', now()->subDay())->groupBy('name')->selectRaw('name, MAX(last_used_at) AS last_used_at')->get()
                ->map(function ($t) use ($status) {
                    $device = Str::after($t->name, 'client-pc:');
                    $printer = json_decode($status["pc_printer:{$device}"] ?? 'null', true);

                    return ['device' => $device, 'last_sync_s' => (int) Carbon::parse($t->last_used_at)->diffInSeconds(now()),
                        'unprinted' => $printer['unprinted'] ?? null, 'printer_error' => $printer['error'] ?? null];
                }),
        ]);
    }

    public function repair(Request $request, string $action, InventoryQuotaService $inventory, RiderService $riders): JsonResponse
    {
        // Strict whitelist: anything else (journal, payment, balance, TrxID) is refused outright.
        abort_unless(in_array($action, self::REPAIRS, true), 403, 'Not a permitted repair.');
        $artisan = function (string $cmd, array $args = []) {
            $code = Artisan::call($cmd, $args);

            return [$code === 0, trim(Artisan::output())];
        };

        [$ok, $output] = match ($action) {
            'retry_failed_jobs' => (function () use ($artisan) {
                $n = DB::table('failed_jobs')->count();
                [$ok] = $n ? $artisan('queue:retry', ['id' => ['all']]) : [true];

                return [$ok, "Re-queued {$n} failed job(s) (SMS, pushes, webhooks). The next cron minute sends them."];
            })(),
            'release_expired_locks' => [true, 'Released '.$inventory->releaseExpiredLocks().' expired quota lock(s).'],
            'redispatch_order' => (function () use ($request, $riders) {
                $order = Order::findOrFail($request->validate(['order_id' => ['required', 'integer']])['order_id']);
                $riders->unassign($order);

                return [true, "Order #{$order->id} is back in the riders' gig feed."];
            })(),
            // Stuck withoutOverlapping mutexes freeze scheduled jobs (quota release, queue, backups) until they expire.
            'reset_frozen_timer' => $artisan('schedule:clear-cache'),
            'run_hosting_check' => $artisan('hosting:check'),
            // Framework caches only: cache:clear would also wipe rate-limit counters and used nonces.
            'clear_cache' => collect(['config:clear', 'route:clear', 'view:clear', 'event:clear'])
                ->map(fn ($cmd) => $artisan($cmd))->reduce(fn ($acc, $r) => [$acc[0] && $r[0], trim($acc[1]."\n".$r[1])], [true, '']),
            // Schema changes can touch the ledger: only with a verified backup from the last 26 hours to roll back to.
            'run_migrations' => ($backup = DB::table('system_status')->where('key', 'last_verified_backup_at')->value('value'))
                && Carbon::parse($backup)->gte(now()->subHours(26))
                ? $artisan('migrate', ['--force' => true])
                : [false, 'Refused: no verified backup in the last 26 hours. Run a backup first.'],
        };

        return response()->json(['action' => $action, 'ok' => $ok, 'output' => Str::limit($output, 4000)], $ok ? 200 : 500);
    }
}
