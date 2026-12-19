<?php

namespace App\Console\Commands;

use App\Http\Middleware\VerifyDccSignature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class DccRotateKey extends Command
{
    protected $signature = 'dcc:rotate-key {client? : Name of the Developer Diagnostics PC this key is for}
        {--revoke : Revoke the client\'s keys without issuing a new one}
        {--list : List keys}';

    protected $description = 'Issue, rotate or revoke the HMAC key of a Developer Diagnostics PC';

    public function handle(): int
    {
        if ($this->option('list')) {
            $this->table(['Key ID', 'Client', 'Created', 'Last used', 'Revoked'], DB::table('dcc_keys')->orderBy('id')
                ->get(['key_id', 'client', 'created_at', 'last_used_at', 'revoked_at'])->map(fn ($k) => (array) $k));

            return self::SUCCESS;
        }
        $client = trim((string) $this->argument('client'));
        if ($client === '' || Str::length($client) > 80) {
            $this->error('Give the client name (max 80 characters), e.g. php artisan dcc:rotate-key "Risalat laptop".');

            return self::INVALID;
        }

        return DB::transaction(function () use ($client) {
            $revoked = DB::table('dcc_keys')->where('client', $client)->whereNull('revoked_at')->update(['revoked_at' => now()]);
            if ($this->option('revoke')) {
                VerifyDccSignature::audit(null, 'CLI', 'dcc:rotate-key --revoke', 200, "revoked {$revoked} key(s) of {$client}", '');
                $this->info("Revoked {$revoked} key(s) of {$client}.");

                return $revoked ? self::SUCCESS : self::FAILURE;
            }
            $keyId = 'dcc_'.Str::lower(Str::random(16));
            $secret = bin2hex(random_bytes(32));
            DB::table('dcc_keys')->insert(['key_id' => $keyId, 'client' => $client, 'secret' => Crypt::encryptString($secret), 'created_at' => now()]);
            VerifyDccSignature::audit($keyId, 'CLI', 'dcc:rotate-key', 200, "issued for {$client}, revoked {$revoked} old", '');

            $this->info("New key for {$client}".($revoked ? " ({$revoked} old key(s) revoked)" : '').'. Paste this pairing key into the Diagnostics PC; it is shown only once:');
            $this->line("{$keyId}.{$secret}");

            return self::SUCCESS;
        });
    }
}
