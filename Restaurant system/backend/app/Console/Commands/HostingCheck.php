<?php

namespace App\Console\Commands;

use App\Services\RestaurantLedgerService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Redis;
use Throwable;

class HostingCheck extends Command
{
    protected $signature = 'hosting:check {--verify-ledger : Also re-hash the whole journal chain}';

    protected $description = 'Check VPS or shared-hosting readiness: PHP/DB versions, triggers, Redis, cron, backups, disk, memory, queue';

    private const LEDGER_TRIGGERS = [
        'journal_entries_no_update', 'journal_entries_no_delete', 'journal_entries_period_lock',
        'journal_lines_no_update', 'journal_lines_no_delete',
    ];

    private array $rows = [];

    public function handle(): int
    {
        $this->rows = [];
        $driver = DB::connection()->getDriverName();
        $this->row('PHP', PHP_VERSION_ID >= 80300 ? 'PASS' : 'WARN', PHP_VERSION.(PHP_VERSION_ID >= 80300 ? '' : ' (use 8.3 or 8.4)'));
        $this->row('Database', 'PASS', $driver.' '.DB::connection()->getPdo()->getAttribute(\PDO::ATTR_SERVER_VERSION));

        if (in_array($driver, ['mariadb', 'mysql'], true)) {
            $version = (string) DB::scalar('SELECT VERSION()');
            if (stripos($version, 'mariadb') !== false) {
                $eol = version_compare(strtok($version, '-'), '10.7', '<');
                $this->row('MariaDB version', $eol ? 'WARN' : 'PASS', $version.($eol ? ' (10.6 and older are end-of-life; move to 11.4)' : ''));
            }

            $found = DB::table('information_schema.TRIGGERS')->whereRaw('TRIGGER_SCHEMA = DATABASE()')
                ->whereIn('TRIGGER_NAME', self::LEDGER_TRIGGERS)->count();
            $grants = collect(DB::select('SHOW GRANTS FOR CURRENT_USER()'))->flatten()->implode(' ');
            $canTrigger = preg_match('/ALL PRIVILEGES|\bTRIGGER\b/i', $grants) === 1;
            $this->row('Ledger triggers', $found === count(self::LEDGER_TRIGGERS) ? 'PASS' : 'WARN',
                $found === count(self::LEDGER_TRIGGERS) ? 'all 5 active'
                    : "{$found}/5 active; TRIGGER grant ".($canTrigger ? 'present (re-run migrations)' : 'missing').': Eloquent guards + hash chain in use');

            $dump = Process::run([config('backup.dump_binary'), '--version']);
            $this->row('Dump binary', $dump->successful() ? 'PASS' : 'FAIL', $dump->successful() ? trim($dump->output()) : config('backup.dump_binary').' not runnable');
        } else {
            $this->row('Ledger triggers', 'WARN', "{$driver}: no triggers; Eloquent guards + hash chain in use");
        }

        foreach (['storage/app', 'storage/framework/cache', 'storage/framework/sessions', 'storage/logs', 'bootstrap/cache'] as $dir) {
            $probe = base_path("{$dir}/.hosting-check-".bin2hex(random_bytes(4)));
            $ok = @file_put_contents($probe, 'ok') === 2 && @unlink($probe);
            $this->row("Writable {$dir}", $ok ? 'PASS' : 'FAIL', $ok ? '' : 'fix permissions (dirs 755, owned by the cPanel user)');
        }

        if (in_array('redis', [config('cache.default'), config('queue.default'), config('session.driver')], true)) {
            try {
                Redis::connection()->ping();
                $this->row('Redis', 'PASS', 'ping ok');
            } catch (Throwable $e) {
                $this->row('Redis', 'FAIL', $e->getMessage());
            }
        }

        $this->age('Cron heartbeat', 'cron_heartbeat_at', 3, 'cron is not running schedule:run every minute');
        $this->row('Backup key', config('backup.key') ? 'PASS' : 'FAIL', config('backup.key') ? '' : 'BACKUP_ENCRYPTION_KEY missing');
        $this->age('Last verified backup', 'last_verified_backup_at', 26 * 60, 'no verified backup in the last 26 h');
        config('backup.offsite_disk')
            ? $this->age('Off-site backup', 'last_offsite_backup_at', 26 * 60, 'no off-site upload in the last 26 h')
            : $this->row('Off-site backup', 'WARN', 'BACKUP_OFFSITE_DISK not set: backups exist only on this server');
        $this->backupChecksum();
        $this->diskAndMemory();

        $oldest = DB::table('jobs')->min('available_at');
        $stuck = $oldest && $oldest < now()->subMinutes(5)->getTimestamp();
        $this->row('Queue', $stuck ? 'WARN' : 'PASS', $stuck ? 'jobs waiting over 5 min' : DB::table('jobs')->count().' queued');
        $failed = DB::table('failed_jobs')->count();
        $this->row('Failed jobs', $failed ? 'WARN' : 'PASS', (string) $failed);

        if ($this->option('verify-ledger')) {
            $ok = app(RestaurantLedgerService::class)->verifyChain();
            $this->row('Ledger hash chain', $ok ? 'PASS' : 'FAIL', $ok ? 'intact' : 'TAMPERING OR CORRUPTION DETECTED');
        }

        $this->table(['Check', 'Result', 'Detail'], $this->rows);

        return collect($this->rows)->contains(fn ($r) => $r[1] === 'FAIL') ? self::FAILURE : self::SUCCESS;
    }

    private function backupChecksum(): void
    {
        $run = DB::table('backup_runs')->where('status', 'verified')->orderByDesc('id')->first();
        $file = $run ? config('backup.path').'/'.$run->file : null;
        match (true) {
            ! $run => $this->row('Backup checksum', 'WARN', 'no verified backup recorded'),
            ! is_file($file) => $this->row('Backup checksum', 'WARN', "{$run->file} pruned or moved"),
            hash_equals($run->sha256, hash_file('sha256', $file)) => $this->row('Backup checksum', 'PASS', $run->file),
            default => $this->row('Backup checksum', 'FAIL', "{$run->file} does not match its recorded SHA-256"),
        };
    }

    /** Shared hosts often hide these (open_basedir, no /proc): SKIP rather than fail. */
    private function diskAndMemory(): void
    {
        $total = @disk_total_space(base_path());
        $free = @disk_free_space(base_path());
        if ($total && $free !== false) {
            $used = (int) round(100 * (1 - $free / $total));
            $this->row('Disk used', $used > 70 ? 'WARN' : 'PASS', "{$used}%");
        } else {
            $this->row('Disk used', 'SKIP', 'not readable on this host');
        }

        $meminfo = @file_get_contents('/proc/meminfo');
        if (! $meminfo || ! preg_match_all('/^(MemTotal|MemAvailable|SwapTotal|SwapFree):\s+(\d+)/m', $meminfo, $m)) {
            $this->row('Memory', 'SKIP', 'restricted on this host');

            return;
        }
        $kb = array_combine($m[1], array_map('intval', $m[2]));
        $avail = isset($kb['MemTotal'], $kb['MemAvailable']) && $kb['MemTotal'] ? (int) round(100 * $kb['MemAvailable'] / $kb['MemTotal']) : null;
        $swap = ($kb['SwapTotal'] ?? 0) > 0 ? (int) round(100 * (1 - ($kb['SwapFree'] ?? 0) / $kb['SwapTotal'])) : 0;
        $tight = ($avail !== null && $avail < 10) || $swap > 50;
        $this->row('Memory', $tight ? 'WARN' : 'PASS', ($avail === null ? 'RAM n/a' : "RAM {$avail}% available").", swap {$swap}% used");
    }

    private function age(string $label, string $key, int $maxMinutes, string $problem): void
    {
        $value = DB::table('system_status')->where('key', $key)->value('value');
        try {
            $at = $value ? Carbon::parse($value) : null;
        } catch (Throwable) {
            $at = null;
        }
        $fresh = $at && $at->gte(now()->subMinutes($maxMinutes));
        $this->row($label, $fresh ? 'PASS' : 'FAIL', $at ? $at->toDateTimeString().($fresh ? '' : " ({$problem})") : "never ({$problem})");
    }

    private function row(string $check, string $result, string $detail): void
    {
        $this->rows[] = [$check, $result, $detail];
    }
}
