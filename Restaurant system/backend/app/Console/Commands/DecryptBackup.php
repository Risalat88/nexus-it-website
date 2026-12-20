<?php

namespace App\Console\Commands;

use App\Support\BackupCipher;
use Illuminate\Console\Command;
use Throwable;

class DecryptBackup extends Command
{
    protected $signature = 'backup:decrypt {file : Encrypted .sql.enc file} {output : Where to write the SQL}';

    protected $description = 'Decrypt and authenticate a backup for restore';

    public function handle(): int
    {
        try {
            $sha = BackupCipher::fromConfig()->decrypt($this->argument('file'), $this->argument('output'));
        } catch (Throwable $e) {
            is_file($this->argument('output')) && unlink($this->argument('output'));
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info("Decrypted to {$this->argument('output')} (sha256 {$sha}).");

        return self::SUCCESS;
    }
}
