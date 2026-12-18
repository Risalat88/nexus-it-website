<?php

namespace App\Console\Commands;

use App\Services\RestaurantLedgerService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Throwable;

class HostingCheck extends Command
{
    protected $signature = 'hosting:check {--verify-ledger : Also re-hash the whole journal chain}';

    protected $description = 'Check shared-hosting readiness: DB triggers, storage permissions, cron heartbeat, backups, queue';

    private const LEDGER_TRIGGERS = [
        'journal_entries_no_update', 'journal_entries_no_delete', 'journal_entries_period_lock',
        'journal_lines_no_update', 'journal_lines_no_delete',
    ];

    private array $rows = [];

    public function handle(): int
    {
        $this->rows = [];
        $driver = DB::connection()->getDriverName();
        $this->row('Database', 'PASS', $driver.' '.DB::connection()->getPdo()->getAttribute(\PDO::ATTR_SERVER_VERSION));

        if (in_array($driver, ['mariadb', 'mysql'], true)) {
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

        $this->age('Cron heartbeat', 'cron_heartbeat_at', 3, 'cron is not running schedule:run every minute');
        $this->row('Backup key', config('backup.key') ? 'PASS' : 'FAIL', config('backup.key') ? '' : 'BACKUP_ENCRYPTION_KEY missing');
        $this->age('Last verified backup', 'last_verified_backup_at', 26 * 60, 'no verified backup in the last 26 h');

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
