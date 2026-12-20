<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PruneGpsPings extends Command
{
    protected $signature = 'gps:prune {--days=7}';

    protected $description = 'Delete GPS pings older than N days, in small batches';

    public function handle(): int
    {
        $cutoff = now()->subDays((int) $this->option('days'));
        $total = 0;
        // Small batches keep row locks short on shared MariaDB.
        do {
            $deleted = DB::table('order_gps_pings')->where('recorded_at', '<', $cutoff)->orderBy('id')->limit(5000)->delete();
            $total += $deleted;
        } while ($deleted === 5000);

        $this->info("Pruned {$total} GPS ping(s).");

        return self::SUCCESS;
    }
}
