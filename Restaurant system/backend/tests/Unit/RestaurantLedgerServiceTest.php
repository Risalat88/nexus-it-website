<?php

namespace Tests\Unit;

use App\Models\JournalEntry;
use App\Models\MealSubscription;
use App\Models\MfsPersonalSim;
use App\Models\Order;
use App\Models\PantryRestock;
use App\Models\Payment;
use App\Models\StockWastageLog;
use App\Models\SubscriptionCalendar;
use App\Models\User;
use App\Services\RestaurantLedgerService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use LogicException;
use Tests\TestCase;

class RestaurantLedgerServiceTest extends TestCase
{
    use RefreshDatabase;

    private RestaurantLedgerService $ledger;

    private User $cashier;

    private User $manager;

    private int $brandId;

    private MfsPersonalSim $sim;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ledger = new RestaurantLedgerService;
        $this->cashier = User::factory()->create();
        $this->manager = User::factory()->create(['manager_pin_hash' => Hash::make('4321')]);
        $this->brandId = DB::table('virtual_brands')->insertGetId(['name' => 'Biryani Box', 'slug' => 'biryani-box']);
        $this->sim = MfsPersonalSim::forceCreate(['provider' => 'bkash', 'number' => '01700000000', 'monthly_cap' => '100000.00']);
        $this->actingAs($this->cashier);
    }

    public function test_every_posting_is_balanced_and_hash_chained(): void
    {
        $order = $this->order('on_demand', vat: '15.00');
        $payment = Payment::forceCreate([
            'order_id' => $order->id, 'method' => 'bkash', 'mode' => 'trxid', 'mfs_personal_sim_id' => $this->sim->id,
            'trx_id' => 'TRX1', 'amount' => '115.00', 'status' => 'approved',
        ]);
        $ingredientId = DB::table('raw_ingredients')->insertGetId(['name' => 'Rice', 'unit' => 'kg']);

        $this->ledger->postPantryRestock(PantryRestock::forceCreate([
            'total_cost' => '500.00', 'paid_via' => 'mfs_sim', 'mfs_personal_sim_id' => $this->sim->id,
            'received_by' => $this->cashier->id, 'received_at' => now(),
        ]));
        $paid = $this->ledger->postOrderPaid($order, $payment);
        $this->ledger->postBomCogs($order, '42.50');
        $this->ledger->postRiderCommission($order, '60.00', '10.00');
        $this->ledger->postRiderMealRedemption($this->order('rider_reward'), '35.25');
        $this->ledger->postWastage(StockWastageLog::forceCreate([
            'raw_ingredient_id' => $ingredientId, 'qty' => '1.000', 'cost' => '40.00', 'reason' => 'spoiled',
            'logged_by' => $this->cashier->id, 'logged_at' => now(),
        ]));

        $this->assertSame(['bkash' => 'mfs_sim_'.$this->sim->id], ['bkash' => $paid->lines[0]->account_code]);
        $this->assertSame('100.00', number_format((float) $paid->lines->firstWhere('account_code', 'food_sales_revenue')->credit, 2));
        $this->assertSame(6, JournalEntry::count());
        $this->assertAllEntriesBalanced();
        $this->assertTrue($this->ledger->verifyChain());
    }

    public function test_subscription_recognition_totals_the_price_exactly(): void
    {
        $sub = MealSubscription::forceCreate([
            'customer_id' => $this->cashier->id, 'virtual_brand_id' => $this->brandId, 'plan_days' => 15, 'plan_type' => 'lunch',
            'status' => 'active', 'price' => '1000.00', 'start_date' => '2026-12-20', 'end_date' => '2027-01-03',
        ]);
        $payment = Payment::forceCreate([
            'meal_subscription_id' => $sub->id, 'method' => 'cod', 'amount' => '1000.00', 'status' => 'approved',
        ]);
        $this->ledger->postSubscriptionUpfront($sub, $payment);

        $rows = collect(range(0, 15))->map(fn (int $d) => SubscriptionCalendar::forceCreate([
            'meal_subscription_id' => $sub->id, 'date' => now()->addDays($d)->toDateString(), 'status' => 'delivered',
        ]));
        $rows->take(15)->each(fn ($row) => $this->ledger->recognizeSubscriptionMeal($row));

        $this->assertSame(
            '1000.00',
            number_format((float) DB::table('journal_lines')->where('account_code', 'recognized_subscription_revenue')->sum('credit'), 2, '.', ''),
        );
        $this->assertAllEntriesBalanced();
        $this->expectException(DomainException::class);
        $this->ledger->recognizeSubscriptionMeal($rows->last());
    }

    public function test_unbalanced_or_repeated_postings_are_rejected(): void
    {
        $order = $this->order('on_demand');

        try {
            $this->ledger->postRiderCommission($order, '0', '0');
            $this->fail('Empty entry was posted.');
        } catch (DomainException) {
        }

        $this->ledger->postBomCogs($order, '10.00');
        $this->expectException(DomainException::class);
        $this->ledger->postBomCogs($order, '10.00');
    }

    public function test_journal_rows_are_append_only_and_tampering_breaks_the_chain(): void
    {
        $entry = $this->ledger->postBomCogs($this->order('on_demand'), '10.00');

        try {
            $entry->lines[0]->forceFill(['debit' => '99.00'])->save();
            $this->fail('Line was updated.');
        } catch (LogicException) {
        }
        try {
            $entry->delete();
            $this->fail('Entry was deleted.');
        } catch (LogicException) {
        }

        if (in_array(DB::getDriverName(), ['mariadb', 'mysql'], true)) {
            // MariaDB triggers refuse even raw SQL edits; the chain stays intact.
            $this->expectExceptionMessage('journal_lines is append-only');
            DB::table('journal_lines')->where('id', $entry->lines[0]->id)->update(['debit' => '99.00']);
        }
        DB::table('journal_lines')->where('id', $entry->lines[0]->id)->update(['debit' => '99.00']);
        $this->assertFalse($this->ledger->verifyChain());
    }

    public function test_locked_period_rejects_postings(): void
    {
        DB::table('accounting_period_locks')->insert([
            'period_start' => now()->startOfMonth()->toDateString(), 'period_end' => now()->endOfMonth()->toDateString(),
            'locked_by' => $this->manager->id,
        ]);

        $this->expectException(DomainException::class);
        $this->ledger->postBomCogs($this->order('on_demand'), '10.00');
    }

    public function test_reversal_needs_a_different_manager_and_cannot_repeat(): void
    {
        $entry = $this->ledger->postBomCogs($this->order('on_demand'), '10.00');

        $this->actingAs($this->manager);
        try {
            $this->ledger->reverseJournalWithApproval($entry, '4321', 'self-approval');
            $this->fail('Manager approved their own void.');
        } catch (DomainException) {
        }

        $this->actingAs($this->cashier);
        try {
            $this->ledger->reverseJournalWithApproval($entry, User::factory()->create(), 'not a manager');
            $this->fail('Non-manager approved a void.');
        } catch (DomainException) {
        }

        $reversal = $this->ledger->reverseJournalWithApproval($entry, '4321', 'wrong item');
        $this->assertSame($entry->id, $reversal->reverses_entry_id);
        $this->assertSame($this->manager->id, $reversal->void_approved_by);
        $this->assertNotNull($reversal->void_pin_verified_at);
        $this->assertSame('cogs', $reversal->lines->firstWhere('credit', '>', 0)->account_code);
        $this->assertAllEntriesBalanced();

        $this->expectException(DomainException::class);
        $this->ledger->reverseJournalWithApproval($entry, $this->manager, 'again');
    }

    private function order(string $mode, string $vat = '0.00'): Order
    {
        return Order::forceCreate(['virtual_brand_id' => $this->brandId, 'mode' => $mode, 'vat_amount' => $vat]);
    }

    private function assertAllEntriesBalanced(): void
    {
        $sums = DB::table('journal_lines')->selectRaw('journal_entry_id, SUM(debit) AS d, SUM(credit) AS c')->groupBy('journal_entry_id')->get();
        $this->assertNotEmpty($sums);
        foreach ($sums as $s) {
            $this->assertSame(round((float) $s->d, 2), round((float) $s->c, 2), "Entry {$s->journal_entry_id} is unbalanced.");
        }
    }
}
