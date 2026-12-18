<?php

namespace App\Console\Commands;

use App\Support\BackupCipher;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use RuntimeException;
use Throwable;

/** SEC-04: dump, encrypt, verify by decrypting, then record checksum. Success is written only after verification. */
class BackupDatabase extends Command
{
    protected $signature = 'backup:database {--connection= : Connection to dump (default: the app connection)}';

    protected $description = 'Dump the database, encrypt it, verify it, and record the result';

    public function handle(): int
    {
        $runId = DB::table('backup_runs')->insertGetId(['status' => 'running', 'started_at' => now()]);
        $dir = config('backup.path');
        $stamp = now()->format('Ymd-His');
        $plain = "{$dir}/.db-{$stamp}.sql";
        $encrypted = "{$dir}/db-{$stamp}.sql.enc";

        try {
            $cipher = BackupCipher::fromConfig();
            if (! is_dir($dir) && ! mkdir($dir, 0700, true)) {
                throw new RuntimeException("Cannot create {$dir}.");
            }

            $this->dump($this->option('connection') ?: DB::getDefaultConnection(), $plain);
            clearstatcache();
            if (! is_file($plain) || filesize($plain) === 0) {
                throw new RuntimeException('Dump is empty.');
            }

            $plainSha = $cipher->encrypt($plain, $encrypted);
            clearstatcache();
            $size = filesize($encrypted);
            if (! $size) {
                throw new RuntimeException('Encrypted backup is empty.');
            }
            if (! hash_equals($plainSha, $cipher->decrypt($encrypted))) {
                throw new RuntimeException('Decrypted backup does not match the dump.');
            }

            $verifiedAt = now();
            $checksum = hash_file('sha256', $encrypted);
            DB::table('backup_runs')->where('id', $runId)->update([
                'status' => 'verified', 'file' => basename($encrypted), 'size_bytes' => $size,
                'sha256' => $checksum, 'plaintext_sha256' => $plainSha, 'verified_at' => $verifiedAt,
            ]);
            DB::table('system_status')->upsert([
                ['key' => 'last_verified_backup_at', 'value' => $verifiedAt->toIso8601String(), 'updated_at' => $verifiedAt],
                ['key' => 'last_verified_backup_sha256', 'value' => $checksum, 'updated_at' => $verifiedAt],
            ], ['key'], ['value', 'updated_at']);
            $this->prune($dir);

            $this->info("Verified {$encrypted} ({$size} bytes, sha256 {$checksum}).");

            return self::SUCCESS;
        } catch (Throwable $e) {
            is_file($encrypted) && unlink($encrypted);
            DB::table('backup_runs')->where('id', $runId)->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 2000)]);
            Log::error('Backup failed', ['error' => $e->getMessage()]);
            $this->error('Backup failed: '.$e->getMessage());

            return self::FAILURE;
        } finally {
            is_file($plain) && unlink($plain);
        }
    }

    private function dump(string $connection, string $path): void
    {
        $config = config("database.connections.{$connection}") ?? throw new RuntimeException("Unknown connection {$connection}.");

        match ($config['driver']) {
            'mariadb', 'mysql' => Process::timeout(1800)
                // Password via env, never argv, so it does not show in the process list.
                ->env(['MYSQL_PWD' => (string) $config['password']])
                ->run([
                    config('backup.dump_binary'), '--single-transaction', '--quick', '--routines', '--triggers', '--no-tablespaces',
                    '--host='.$config['host'], '--port='.$config['port'], '--user='.$config['username'],
                    '--result-file='.$path, $config['database'],
                ])->throw(),
            'sqlite' => $config['database'] !== ':memory:' && copy($config['database'], $path)
                ?: throw new RuntimeException('SQLite database file cannot be copied.'),
            default => throw new RuntimeException("Driver {$config['driver']} is not supported."),
        };
    }

    private function prune(string $dir): void
    {
        $files = glob("{$dir}/db-*.sql.enc") ?: [];
        sort($files);
        foreach (array_slice($files, 0, max(0, count($files) - config('backup.keep'))) as $old) {
            unlink($old);
        }
    }
}
