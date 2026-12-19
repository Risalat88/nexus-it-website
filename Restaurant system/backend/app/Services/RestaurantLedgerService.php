<?php

namespace App\Services;

use App\Models\Account;
use App\Models\JournalEntry;
use App\Models\MealSubscription;
use App\Models\MfsPersonalSim;
use App\Models\Order;
use App\Models\PantryRestock;
use App\Models\Payment;
use App\Models\StockWastageLog;
use App\Models\SubscriptionCalendar;
use App\Models\User;
use DomainException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class RestaurantLedgerService
{
    private const HASHED = [
        'posted_at', 'event', 'source_type', 'source_id', 'cost_center_brand_id', 'created_by',
        'reverses_entry_id', 'void_reason', 'void_requested_by', 'void_approved_by',
    ];

    public function postPantryRestock(PantryRestock $restock): JournalEntry
    {
        $credit = match ($restock->paid_via) {
            'cash' => 'cash',
            'mfs_sim' => $this->simAccount($restock->sim),
            'supplier_payable' => 'supplier_payable',
        };
        $amount = $this->minor($restock->total_cost);

        return $this->post('pantry_restock', $restock, null, [
            ['raw_material_inventory', $amount, 0],
            [$credit, 0, $amount],
        ]);
    }

    public function postOrderPaid(Order $order, Payment $payment): JournalEntry
    {
        $this->assertApproved($payment, $order);
        $amount = $this->minor($payment->amount);
        $vat = $this->minor($order->vat_amount);
        if ($vat > $amount) {
            throw new DomainException('VAT exceeds the amount paid.');
        }

        // Multi-brand basket: each brand's food lines go to its own cost center; delivery fee and rounding to the order's brand.
        $revenue = $amount - $vat;
        // Cash taken in the shop (table or counter pickup) is cash; a rider's COD sits in clearing until deposited.
        $lines = [[$this->receiptAccount($payment, $order->delivery_zone_id === null ? 'cash' : 'cod_clearing'), $amount, 0]];
        $byBrand = DB::table('order_items')->join('menu_items', 'menu_items.id', '=', 'order_items.menu_item_id')
            ->where('order_items.order_id', $order->id)->where('menu_items.virtual_brand_id', '!=', $order->virtual_brand_id)
            ->groupBy('menu_items.virtual_brand_id')->selectRaw('menu_items.virtual_brand_id AS brand, SUM(order_items.line_total) AS total')
            ->pluck('total', 'brand');
        foreach ($byBrand as $brand => $total) {
            $share = min($revenue, $this->minor($total));
            $lines[] = ['food_sales_revenue', 0, $share, (int) $brand];
            $revenue -= $share;
        }
        $lines[] = ['food_sales_revenue', 0, $revenue];
        $lines[] = ['vat_payable', 0, $vat];

        return $this->post('order_paid', $payment, $order->virtual_brand_id, $lines);
    }

    public function postSubscriptionUpfront(MealSubscription $sub, Payment $payment): JournalEntry
    {
        $this->assertApproved($payment);
        $amount = $this->minor($payment->amount);
        if ($amount !== $this->minor($sub->price)) {
            throw new DomainException('Upfront payment must equal the subscription price.');
        }

        return $this->post('subscription_upfront', $payment, $sub->virtual_brand_id, [
            [$this->receiptAccount($payment, 'cash'), $amount, 0],
            ['unearned_subscription_liability', 0, $amount],
        ]);
    }

    public function recognizeSubscriptionMeal(SubscriptionCalendar $row): JournalEntry
    {
        if ($row->status !== 'delivered') {
            throw new DomainException('Only delivered meals are recognized.');
        }
        $sub = $row->subscription;
        $days = (int) $sub->plan_days;
        $recognized = JournalEntry::where('event', 'subscription_meal')
            ->where('source_type', $row->getMorphClass())
            ->whereIn('source_id', SubscriptionCalendar::where('meal_subscription_id', $sub->id)->select('id'))
            ->count();
        if ($recognized >= $days) {
            throw new DomainException('All meals of this subscription are already recognized.');
        }
        // Split in paisa; the remainder goes to the earliest meals so the total equals the price exactly.
        $price = $this->minor($sub->price);
        $amount = intdiv($price, $days) + ($recognized < $price % $days ? 1 : 0);

        return $this->post('subscription_meal', $row, $sub->virtual_brand_id, [
            ['unearned_subscription_liability', $amount, 0],
            ['recognized_subscription_revenue', 0, $amount],
        ]);
    }

    public function postBomCogs(Order $order, string|float $cogsTotal): JournalEntry
    {
        $amount = $this->minor($cogsTotal);

        return $this->post('bom_cogs', $order, $order->virtual_brand_id, [
            ['cogs', $amount, 0],
            ['raw_material_inventory', 0, $amount],
        ]);
    }

    public function postRiderCommission(Order $order, string|float $baseFee, string|float $bonusFee): JournalEntry
    {
        $base = $this->minor($baseFee);
        $bonus = $this->minor($bonusFee);

        return $this->post('rider_commission', $order, $order->virtual_brand_id, [
            ['delivery_commission_expense', $base, 0],
            ['delivery_commission_expense', $bonus, 0],
            ['rider_earnings_payable', 0, $base + $bonus],
        ]);
    }

    public function postRiderMealRedemption(Order $order, string|float $rawCogs): JournalEntry
    {
        if ($order->mode !== 'rider_reward') {
            throw new DomainException('Only rider_reward orders are redemptions.');
        }
        $amount = $this->minor($rawCogs);

        return $this->post('rider_meal_redemption', $order, $order->virtual_brand_id, [
            ['rider_incentive_expense', $amount, 0],
            ['raw_material_inventory', 0, $amount],
        ]);
    }

    public function postWastage(StockWastageLog $log): JournalEntry
    {
        $amount = $this->minor($log->cost);

        return $this->post('wastage', $log, null, [
            ['kitchen_wastage_expense', $amount, 0],
            ['raw_material_inventory', 0, $amount],
        ]);
    }

    /** SEC-02: voids are reversing entries approved by a different manager (their User, or their PIN). */
    public function reverseJournalWithApproval(JournalEntry $journal, User|string $approverPinOrSecondUser, string $reason): JournalEntry
    {
        $requester = auth()->user() ?? throw new DomainException('A void needs an authenticated requester.');
        if (trim($reason) === '') {
            throw new DomainException('A void needs a reason.');
        }
        if ($journal->reverses_entry_id !== null) {
            throw new DomainException('A reversal cannot be reversed.');
        }

        $byPin = is_string($approverPinOrSecondUser);
        $approver = $byPin
            // shortcut: no attempt throttling here; rate-limit the calling route.
            ? User::whereNotNull('manager_pin_hash')->whereKeyNot($requester->getKey())->get()
                ->first(fn (User $u) => Hash::check($approverPinOrSecondUser, $u->manager_pin_hash))
            : $approverPinOrSecondUser;
        if (! $approver || $approver->is($requester) || $approver->manager_pin_hash === null) {
            throw new DomainException('A void needs approval from a different manager.');
        }

        $lines = $journal->lines->map(fn ($l) => [$l->account_code, $this->minor($l->credit), $this->minor($l->debit), $this->brand($l->cost_center_brand_id)])->all();

        return $this->post('reversal', $journal, $journal->cost_center_brand_id, $lines, [
            'reverses_entry_id' => $journal->id,
            'void_reason' => $reason,
            'void_requested_by' => $requester->getKey(),
            'void_approved_by' => $approver->getKey(),
            'void_pin_verified_at' => $byPin ? now()->format('Y-m-d H:i:s') : null,
            'void_approved_at' => now()->format('Y-m-d H:i:s'),
        ]);
    }

    public function verifyChain(): bool
    {
        $prev = null;
        foreach (JournalEntry::with('lines')->lazyById() as $entry) {
            $lines = $entry->lines->map(fn ($l) => [$l->account_code, $this->minor($l->debit), $this->minor($l->credit), $this->brand($l->cost_center_brand_id)])->all();
            $attrs = $entry->getAttributes();
            if ($attrs['prev_hash'] !== $prev || $attrs['hash'] !== $this->digest($prev, $attrs, $lines)) {
                return false;
            }
            $prev = $attrs['hash'];
        }

        return true;
    }

    /** @param  list<array{0: string, 1: int, 2: int}>  $lines  [account_code, debit paisa, credit paisa] */
    private function post(string $event, Model $source, ?int $brandId, array $lines, array $extra = []): JournalEntry
    {
        // Each line: [code, debit, credit, brand]; brand defaults to the entry's cost center and is part of the hash.
        $lines = array_values(array_map(fn (array $l) => [$l[0], $l[1], $l[2], $this->brand($l[3] ?? $brandId)],
            array_filter($lines, fn (array $l) => $l[1] !== 0 || $l[2] !== 0)));
        $this->assertBalanced($lines);
        $postedAt = now()->format('Y-m-d H:i:s');
        $this->assertPeriodOpen($postedAt);

        return DB::transaction(function () use ($event, $source, $brandId, $lines, $extra, $postedAt) {
            if (JournalEntry::where('source_type', $source->getMorphClass())->where('source_id', $source->getKey())->where('event', $event)->exists()) {
                throw new DomainException("{$event} is already posted for this record.");
            }

            $attrs = [
                'posted_at' => $postedAt,
                'event' => $event,
                'source_type' => $source->getMorphClass(),
                'source_id' => $source->getKey(),
                'cost_center_brand_id' => $brandId,
                'created_by' => auth()->id(),
            ] + $extra;
            // Lock the chain tip so concurrent postings cannot fork the hash chain.
            $prev = JournalEntry::orderByDesc('id')->lockForUpdate()->value('hash');
            $entry = JournalEntry::forceCreate($attrs + ['prev_hash' => $prev, 'hash' => $this->digest($prev, $attrs, $lines)]);

            foreach ($lines as [$code, $debit, $credit, $lineBrand]) {
                $entry->lines()->forceCreate([
                    'account_code' => $code,
                    'cost_center_brand_id' => $lineBrand,
                    'debit' => $this->decimal($debit),
                    'credit' => $this->decimal($credit),
                ]);
            }

            return $entry->load('lines');
        });
    }

    private function assertBalanced(array $lines): void
    {
        foreach ($lines as [, $debit, $credit]) {
            if ($debit < 0 || $credit < 0 || ($debit > 0) === ($credit > 0)) {
                throw new DomainException('Each line needs exactly one positive side.');
            }
        }
        if (count($lines) < 2 || array_sum(array_column($lines, 1)) !== array_sum(array_column($lines, 2))) {
            throw new DomainException('Journal entry is not balanced.');
        }
    }

    private function assertPeriodOpen(string $postedAt): void
    {
        $date = substr($postedAt, 0, 10);
        if (DB::table('accounting_period_locks')->whereDate('period_start', '<=', $date)->whereDate('period_end', '>=', $date)->exists()) {
            throw new DomainException('The accounting period is locked.');
        }
    }

    private function assertApproved(Payment $payment, ?Order $order = null): void
    {
        if ($payment->status !== 'approved') {
            throw new DomainException('Only approved payments are posted.');
        }
        if ($order && (int) $payment->order_id !== (int) $order->id) {
            throw new DomainException('Payment does not belong to this order.');
        }
    }

    private function receiptAccount(Payment $payment, string $codAccount): string
    {
        return match ($payment->method) {
            'cod' => $codAccount,
            'bkash', 'nagad' => $payment->mode === 'official_api' ? "{$payment->method}_merchant" : $this->simAccount($payment->sim),
        };
    }

    private function simAccount(?MfsPersonalSim $sim): string
    {
        if (! $sim) {
            throw new DomainException('An MFS SIM is required.');
        }
        $code = "mfs_sim_{$sim->id}";
        if (! Account::where('code', $code)->exists()) {
            Account::forceCreate([
                'code' => $code,
                'name' => ucfirst($sim->provider)." SIM {$sim->number}",
                'type' => 'asset',
                'mfs_personal_sim_id' => $sim->id,
            ]);
        }

        return $code;
    }

    private function digest(?string $prev, array $attrs, array $lines): string
    {
        $header = array_map(fn ($k) => isset($attrs[$k]) ? (string) $attrs[$k] : null, array_combine(self::HASHED, self::HASHED));

        return hash('sha256', json_encode([$prev, $header, $lines]));
    }

    private function brand(mixed $id): ?int
    {
        return $id === null ? null : (int) $id;
    }

    private function minor(string|float|int|null $amount): int
    {
        return (int) round(((float) $amount) * 100);
    }

    private function decimal(int $minor): string
    {
        return intdiv($minor, 100).'.'.str_pad((string) ($minor % 100), 2, '0', STR_PAD_LEFT);
    }
}
