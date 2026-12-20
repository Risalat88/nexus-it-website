<?php

namespace Tests\Feature;

use App\Jobs\SendOwnerSms;
use App\Models\JournalEntry;
use App\Models\Order;
use App\Models\User;
use App\Services\InventoryQuotaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\TestCase;

class InventoryQuotaTest extends TestCase
{
    use RefreshDatabase;

    private InventoryQuotaService $inventory;

    private int $brandId;

    private int $rice;

    private int $chicken;

    private int $biryani;

    private int $pulao;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->inventory = app(InventoryQuotaService::class);
        $this->brandId = DB::table('virtual_brands')->insertGetId(['name' => 'Biryani Box', 'slug' => 'biryani-box']);
        $this->rice = DB::table('raw_ingredients')->insertGetId(['name' => 'Rice', 'unit' => 'kg', 'current_qty' => 10, 'low_stock_threshold' => 2, 'avg_cost' => 100]);
        $this->chicken = DB::table('raw_ingredients')->insertGetId(['name' => 'Chicken', 'unit' => 'kg', 'current_qty' => 4, 'low_stock_threshold' => 1, 'avg_cost' => 300]);
        $this->biryani = DB::table('menu_items')->insertGetId(['virtual_brand_id' => $this->brandId, 'name' => 'Biryani', 'price' => 250]);
        $this->pulao = DB::table('menu_items')->insertGetId(['virtual_brand_id' => $this->brandId, 'name' => 'Pulao', 'price' => 180]);
        DB::table('recipe_bom_lines')->insert([
            ['menu_item_id' => $this->biryani, 'raw_ingredient_id' => $this->rice, 'qty' => 0.25, 'wastage_pct' => 0],
            ['menu_item_id' => $this->biryani, 'raw_ingredient_id' => $this->chicken, 'qty' => 0.2, 'wastage_pct' => 0],
            ['menu_item_id' => $this->pulao, 'raw_ingredient_id' => $this->rice, 'qty' => 0.2, 'wastage_pct' => 0],
        ]);
    }

    public function test_capacity_reserves_subscriptions_first_and_splits_shared_rice(): void
    {
        $customer = User::factory()->create();
        $subId = DB::table('meal_subscriptions')->insertGetId([
            'customer_id' => $customer->id, 'virtual_brand_id' => $this->brandId, 'plan_days' => 30, 'plan_type' => 'lunch',
            'status' => 'active', 'price' => 6000, 'start_date' => today(), 'end_date' => today()->addDays(29),
        ]);
        DB::table('subscription_calendar')->insert([
            'meal_subscription_id' => $subId, 'date' => today()->toDateString(), 'status' => 'scheduled',
            'menu_selection_json' => json_encode([['menu_item_id' => $this->biryani, 'qty' => 2]]),
        ]);

        $capacity = collect($this->inventory->estimateCapacity())->keyBy('menu_item_id');

        // Chicken after reservation: 4 - 2*0.2 = 3.6 kg; per portion 0.2 * 1.04 = 0.208 -> 17.
        $this->assertSame(17, $capacity[$this->biryani]['max_portions']);
        $this->assertSame('Chicken', $capacity[$this->biryani]['bottleneck']['name']);
        $this->assertSame(2, $capacity[$this->biryani]['subscription_reserved_qty']);
        // Rice left 9.5 kg, split evenly (no sales yet): pulao 4.75 / 0.208 = 22; biryani 4.75 / 0.26 = 18, chicken 17.
        $this->assertSame(17, $capacity[$this->biryani]['suggested_on_demand_qty']);
        $this->assertSame(22, $capacity[$this->pulao]['suggested_on_demand_qty']);
        $this->assertSame(45, $capacity[$this->pulao]['max_portions']);
    }

    public function test_cached_availability_is_refreshed_by_quota_locks(): void
    {
        $this->inventory->publishQuotas(today()->toDateString(), [$this->biryani => 3]);
        $this->getJson('/api/v1/menu/availability')->assertJsonPath('items.0.remaining_qty', 3);

        DB::table('daily_quotas')->update(['on_demand_qty' => 99]); // bypasses the service: cached value stands
        $this->getJson('/api/v1/menu/availability')->assertJsonPath('items.0.remaining_qty', 3);

        DB::table('daily_quotas')->update(['on_demand_qty' => 3]);
        $this->inventory->lockQuota($this->order($this->biryani, 2));
        $this->getJson('/api/v1/menu/availability')->assertJsonPath('items.0.remaining_qty', 1);
    }

    public function test_lock_commit_and_expiry_move_quota_atomically(): void
    {
        $this->inventory->publishQuotas(today()->toDateString(), [$this->biryani => 3]);
        $first = $this->order($this->biryani, 2);

        $this->inventory->lockQuota($first);
        $this->assertQuota(on: 1, locked: 2);

        try {
            $this->inventory->lockQuota($this->order($this->biryani, 2));
            $this->fail('Over-sold quota was locked.');
        } catch (ConflictHttpException) {
        }
        $this->assertQuota(on: 1, locked: 2);

        $this->inventory->commitQuota($first);
        $this->assertQuota(on: 1, locked: 0);

        $late = $this->order($this->biryani, 1);
        $this->inventory->lockQuota($late);
        $this->travel(13)->minutes();
        $this->assertSame(1, $this->inventory->releaseExpiredLocks());
        $this->assertQuota(on: 1, locked: 0);

        $this->expectException(ConflictHttpException::class);
        $this->inventory->commitQuota($late);
    }

    public function test_bom_deduction_raises_amber_then_red_and_restock_clears_it(): void
    {
        $this->inventory->publishQuotas(today()->toDateString(), [$this->biryani => 50, $this->pulao => 50]);

        $this->inventory->deductBomForOrder($this->order($this->biryani, 15)); // chicken 4 - 3 = 1 kg (= threshold)
        $this->assertDatabaseHas('stock_alarms', ['raw_ingredient_id' => $this->chicken, 'tier' => 'amber', 'status' => 'open']);
        Queue::assertPushed(SendOwnerSms::class, 1);
        $this->assertSame(1, JournalEntry::where('event', 'bom_cogs')->count());

        $this->inventory->deductBomForOrder($this->order($this->biryani, 5)); // chicken 0
        $this->assertDatabaseHas('stock_alarms', ['raw_ingredient_id' => $this->chicken, 'tier' => 'red', 'status' => 'open']);
        $this->assertDatabaseHas('stock_alarms', ['raw_ingredient_id' => $this->chicken, 'tier' => 'amber', 'status' => 'resolved']);
        $menu = collect($this->getJson('/api/v1/menu/availability')->assertOk()->json('items'))->keyBy('menu_item_id');
        $this->assertTrue($menu[$this->biryani]['sold_out']);
        $this->assertFalse($menu[$this->pulao]['sold_out']);
        $this->assertArrayNotHasKey('avg_cost', $menu[$this->biryani]);

        $this->inventory->logPantryRestock([
            'paid_via' => 'cash', 'lines' => [['raw_ingredient_id' => $this->chicken, 'qty' => 5, 'unit_cost' => 400]],
        ], User::factory()->create(['role' => 'manager']));
        $this->assertDatabaseMissing('stock_alarms', ['raw_ingredient_id' => $this->chicken, 'status' => 'open']);
        $this->assertSame(0, DB::table('menu_items')->where('id', $this->biryani)->value('is_sold_out') ? 1 : 0);
        $this->assertEquals(400.0, (float) DB::table('raw_ingredients')->where('id', $this->chicken)->value('avg_cost'));
    }

    public function test_exhausted_daily_quota_is_red_and_sold_out(): void
    {
        $this->inventory->publishQuotas(today()->toDateString(), [$this->pulao => 1]);
        $this->inventory->lockQuota($order = $this->order($this->pulao, 1));
        $this->inventory->commitQuota($order);

        $quotaId = DB::table('daily_quotas')->where('menu_item_id', $this->pulao)->value('id');
        $this->assertDatabaseHas('stock_alarms', ['daily_quota_id' => $quotaId, 'tier' => 'red', 'status' => 'open']);
        $menu = collect($this->getJson('/api/v1/menu/availability')->json('items'))->keyBy('menu_item_id');
        $this->assertTrue($menu[$this->pulao]['sold_out']);
    }

    public function test_manager_routes_require_manager_or_owner(): void
    {
        $this->getJson('/api/v1/manager/capacity')->assertUnauthorized();

        Sanctum::actingAs(User::factory()->create(['role' => 'cashier']));
        $this->getJson('/api/v1/manager/capacity')->assertForbidden();

        Sanctum::actingAs(User::factory()->create(['role' => 'owner']));
        $this->getJson('/api/v1/manager/capacity')->assertOk()->assertJsonCount(2, 'items');
    }

    public function test_wastage_endpoint_reduces_stock_and_posts_expense(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'manager']));

        $this->postJson('/api/v1/manager/pantry/wastage', ['raw_ingredient_id' => $this->rice, 'qty' => 0.5, 'reason' => 'burnt'])
            ->assertCreated()->assertJsonPath('cost', '50.00');

        $this->assertEquals(9.5, (float) DB::table('raw_ingredients')->where('id', $this->rice)->value('current_qty'));
        $this->assertSame(1, JournalEntry::where('event', 'wastage')->count());
    }

    private function order(int $menuItemId, int $qty): Order
    {
        $order = Order::forceCreate(['virtual_brand_id' => $this->brandId, 'mode' => 'on_demand']);
        DB::table('order_items')->insert(['order_id' => $order->id, 'menu_item_id' => $menuItemId, 'qty' => $qty, 'unit_price' => 0, 'line_total' => 0]);

        return $order;
    }

    private function assertQuota(int $on, int $locked): void
    {
        $q = DB::table('daily_quotas')->where('menu_item_id', $this->biryani)->first();
        $this->assertSame([$on, $locked], [(int) $q->on_demand_qty, (int) $q->soft_locked_qty]);
    }
}
