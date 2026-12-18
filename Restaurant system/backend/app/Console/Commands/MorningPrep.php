<?php

namespace App\Console\Commands;

use App\Models\SubscriptionCalendar;
use App\Services\InventoryQuotaService;
use App\Services\RestaurantLedgerService;
use App\Services\SubscriptionService;
use DomainException;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class MorningPrep extends Command
{
    protected $signature = 'restaurant:morning-prep {--date= : Y-m-d, default today}';

    protected $description = 'Reserve subscription quotas, save the prep sheet, and recognize delivered subscription meals';

    public function handle(InventoryQuotaService $inventory, SubscriptionService $subscriptions, RestaurantLedgerService $ledger): int
    {
        $date = $this->option('date') ?: today()->toDateString();

        $inventory->reserveSubscriptionQuotas($date);
        Storage::put("prep-sheets/{$date}.json", json_encode($subscriptions->prepSheet($date), JSON_PRETTY_PRINT));

        $recognized = 0;
        $pending = SubscriptionCalendar::where('status', 'delivered')
            ->whereNotExists(fn ($q) => $q->from('journal_entries')->where('event', 'subscription_meal')
                ->where('source_type', (new SubscriptionCalendar)->getMorphClass())->whereColumn('source_id', 'subscription_calendar.id'))
            ->orderBy('id')->get();
        foreach ($pending as $row) {
            try {
                $ledger->recognizeSubscriptionMeal($row);
                $recognized++;
            } catch (DomainException $e) {
                $this->warn("Calendar row {$row->id}: {$e->getMessage()}");
            }
        }

        $this->info("Quotas reserved and prep sheet saved for {$date}; {$recognized} meal(s) recognized.");

        return self::SUCCESS;
    }
}
