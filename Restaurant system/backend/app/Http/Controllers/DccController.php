<?php

namespace App\Http\Controllers;

use App\Http\Middleware\VerifyDccSignature;
use App\Models\Order;
use App\Models\Payment;
use App\Models\TenantLicense;
use App\Services\InventoryQuotaService;
use App\Services\RestaurantLedgerService;
use App\Services\RiderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Developer Diagnostics PC: read-only health plus a strict whitelist of repairs. Nothing here can touch money or the ledger. */
class DccController extends Controller
{
    public const REPAIRS = ['retry_failed_jobs', 'release_expired_locks', 'redispatch_order', 'reset_frozen_timer', 'run_hosting_check', 'clear_cache', 'run_migrations', 'verify_offsite_backup'];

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

        $license = TenantLicense::current();
        $offsite = DB::table('backup_runs')->whereIn('storage', ['s3', 'b2'])->where('status', 'verified')->orderByDesc('id')->first(['storage', 'sha256', 'verified_at']);
        $offsiteAt = $at($offsite?->verified_at);
        $vps = self::vps();

        return response()->json([
            'server_time' => now()->toIso8601String(),
            'license' => self::licenseState($license),
            'hosting_type' => config('system.hosting_type') ?? (config('cache.default') === 'redis' ? 'vps_cloudpanel' : 'whm_reseller'),
            'mariadb_version' => in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true) ? DB::connection()->getPdo()->getAttribute(\PDO::ATTR_SERVER_VERSION) : null,
            'redis_status' => self::redisStatus(),
            'gps_store' => config('cache.default') === 'redis' ? 'redis' : 'mariadb',
            'disk_used_pct' => $vps['disk_used_pct'],
            'ram_swap_pct' => $vps['ram_available_pct'] === null ? null : ['ram' => 100 - $vps['ram_available_pct'], 'swap' => $vps['swap_used_pct']],
            'php_fpm_hint' => self::fpmHint($vps),
            'vps' => $vps,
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
                'offsite' => ['status' => $status['backup_offsite'] ?? 'not_configured', 'storage' => $offsite?->storage, 'sha256' => $offsite?->sha256,
                    'at' => $offsiteAt?->toIso8601String(), 'age_h' => $offsiteAt ? round($offsiteAt->diffInMinutes(now()) / 60, 1) : null],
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
            'verify_offsite_backup' => self::verifyOffsite(),
            'run_migrations' => ($backup = DB::table('system_status')->where('key', 'last_verified_backup_at')->value('value'))
                && Carbon::parse($backup)->gte(now()->subHours(26))
                ? $artisan('migrate', ['--force' => true])
                : [false, 'Refused: no verified backup in the last 26 hours. Run a backup first.'],
        };

        return response()->json(['action' => $action, 'ok' => $ok, 'output' => Str::limit($output, 4000)], $ok ? 200 : 500);
    }

    /** Licence switches from the developer only. Billing state, never money: orders, payments and the ledger are not touched. */
    public function license(Request $request): JsonResponse
    {
        $data = $request->validate([
            'plan_tier' => ['sometimes', 'in:starter_mobile_only,pro_hybrid,private_buyout'],
            'billing_cycle' => ['sometimes', 'in:monthly,annual'],
            'status' => ['sometimes', 'in:active,grace,read_only_locked'],
            'paid_until' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'prohibits:extend_months'],
            'extend_months' => ['sometimes', 'integer', 'in:1,12'],
            'grace_ends_at' => ['sometimes', 'nullable', 'date', 'after:now'],
        ]);
        abort_if($data === [], 422, 'Nothing to change.');
        $license = TenantLicense::current();
        $before = self::licenseState($license);
        if (isset($data['extend_months'])) {
            $from = $license->paid_until && $license->paid_until->isFuture() ? $license->paid_until->copy() : today();
            $license->paid_until = $from->addMonthsNoOverflow($data['extend_months']);
        }
        $license->forceFill(collect($data)->only(['plan_tier', 'billing_cycle', 'status', 'paid_until', 'grace_ends_at'])->all());
        if ($license->status === 'grace') {
            $license->grace_ends_at ??= now()->addDays(7);
        } elseif (! array_key_exists('grace_ends_at', $data)) {
            $license->grace_ends_at = null;
        }
        $license->forceFill(['updated_by_dcc_at' => now()])->save();
        app(InventoryQuotaService::class)->forgetAvailability();

        $after = self::licenseState($license);
        $changed = collect($after)->filter(fn ($v, $k) => $before[$k] !== $v)->map(fn ($v, $k) => "{$k}: ".($before[$k] ?? 'null').' -> '.($v ?? 'null'));
        VerifyDccSignature::audit((string) $request->header('X-DCC-Key-Id'), 'POST', 'license-change', 200, $changed->implode('; ') ?: 'no change', hash('sha256', $request->getContent()), $request->ip());

        return response()->json($after);
    }

    private static function licenseState(TenantLicense $l): array
    {
        return ['plan_tier' => $l->plan_tier, 'billing_cycle' => $l->billing_cycle ?? 'monthly', 'paid_until' => $l->paid_until?->toDateString(),
            'grace_ends_at' => $l->grace_ends_at?->toIso8601String(), 'status' => $l->status, 'maps_provider' => $l->maps_provider];
    }

    /** ok / down when Redis backs the cache or queue; not_used on shared hosting. */
    private static function redisStatus(): string
    {
        if (! in_array('redis', [config('cache.default'), config('queue.default')], true)) {
            return 'not_used';
        }
        try {
            Redis::connection()->ping();

            return 'ok';
        } catch (\Throwable) {
            return 'down';
        }
    }

    /** Plain hint on PHP-FPM pressure from load and memory; null where the host hides both. */
    private static function fpmHint(array $v): ?string
    {
        if ($v['load_1m'] === null && $v['ram_available_pct'] === null) {
            return null;
        }
        if ($v['cpus'] && $v['load_1m'] > $v['cpus'] * 1.5) {
            return 'CPU saturated: PHP-FPM workers are queueing. Resize (4 GB -> 8 GB) or move clients to a second VPS.';
        }
        if (($v['ram_available_pct'] ?? 100) < 10 || ($v['swap_used_pct'] ?? 0) > 50) {
            return 'Memory tight: lower pm.max_children or resize to the next RAM tier.';
        }

        return 'ok';
    }

    /** RAM/swap, disk and DB version for the resize hint; null where shared hosting hides them. */
    private static function vps(): array
    {
        $total = @disk_total_space(base_path());
        $free = @disk_free_space(base_path());
        $kb = [];
        if (preg_match_all('/^(MemTotal|MemAvailable|SwapTotal|SwapFree):\s+(\d+)/m', (string) @file_get_contents('/proc/meminfo'), $m)) {
            $kb = array_combine($m[1], array_map('intval', $m[2]));
        }
        $load = function_exists('sys_getloadavg') ? sys_getloadavg() : false;

        return [
            'disk_used_pct' => $total && $free !== false ? (int) round(100 * (1 - $free / $total)) : null,
            'ram_total_mb' => isset($kb['MemTotal']) ? intdiv($kb['MemTotal'], 1024) : null,
            'ram_available_pct' => ($kb['MemTotal'] ?? 0) > 0 && isset($kb['MemAvailable']) ? (int) round(100 * $kb['MemAvailable'] / $kb['MemTotal']) : null,
            'swap_used_pct' => ($kb['SwapTotal'] ?? 0) > 0 ? (int) round(100 * (1 - ($kb['SwapFree'] ?? 0) / $kb['SwapTotal'])) : ($kb ? 0 : null),
            'load_1m' => $load ? round($load[0], 2) : null,
            'cpus' => is_readable('/proc/cpuinfo') ? max(1, substr_count((string) @file_get_contents('/proc/cpuinfo'), 'processor')) : null,
            'db' => DB::connection()->getDriverName().' '.DB::connection()->getPdo()->getAttribute(\PDO::ATTR_SERVER_VERSION),
        ];
    }

    /** Confirms the newest off-site copy is really there with the size we uploaded. Read-only. */
    private static function verifyOffsite(): array
    {
        if (! $disk = config('backup.offsite_disk')) {
            return [false, 'Off-site backup is not configured (BACKUP_OFFSITE_DISK).'];
        }
        $run = DB::table('backup_runs')->whereIn('storage', ['s3', 'b2'])->orderByDesc('id')->first(['file', 'size_bytes', 'verified_at']);
        if (! $run) {
            return [false, 'No backup has been copied off-site yet.'];
        }
        try {
            $size = Storage::disk($disk)->size('backups/'.$run->file);
        } catch (\Throwable $e) {
            return [false, "backups/{$run->file} is missing off-site: ".$e->getMessage()];
        }

        return $size === (int) $run->size_bytes
            ? [true, "backups/{$run->file} is off-site, {$size} bytes, from {$run->verified_at}."]
            : [false, "backups/{$run->file} off-site is {$size} bytes; expected {$run->size_bytes}."];
    }
}
