<?php

namespace Tests\Feature;

use App\Jobs\SendCustomerPush;
use App\Models\JournalEntry;
use App\Models\Order;
use App\Models\RiderProfile;
use App\Models\User;
use App\Services\InventoryQuotaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OrderLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private const DROP = ['lat' => 23.7808875, 'lng' => 90.4161712];

    private int $itemId;

    private int $zoneId;

    private User $customer;

    private User $kitchen;

    private User $manager;

    private User $riderUser;

    private RiderProfile $rider;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $brandId = DB::table('virtual_brands')->insertGetId(['name' => 'Biryani Box', 'slug' => 'biryani-box']);
        $this->itemId = DB::table('menu_items')->insertGetId(['virtual_brand_id' => $brandId, 'name' => 'Biryani', 'price' => 200]);
        $rice = DB::table('raw_ingredients')->insertGetId(['name' => 'Rice', 'unit' => 'kg', 'current_qty' => 10, 'low_stock_threshold' => 1, 'avg_cost' => 100]);
        DB::table('recipe_bom_lines')->insert(['menu_item_id' => $this->itemId, 'raw_ingredient_id' => $rice, 'qty' => 0.25, 'wastage_pct' => 0]);
        app(InventoryQuotaService::class)->publishQuotas(today()->toDateString(), [$this->itemId => 10]);
        $this->zoneId = DB::table('delivery_zones')->insertGetId([
            'name' => 'Gulshan', 'radius_km' => 3, 'sla_minutes' => 30, 'base_fee' => 50, 'on_time_bonus' => 20, 'late_base_fee' => 30,
        ]);
        $this->customer = User::factory()->create(['role' => 'customer']);
        $this->kitchen = User::factory()->create(['role' => 'kitchen']);
        $this->manager = User::factory()->create(['role' => 'manager']);
        $this->riderUser = User::factory()->create(['role' => 'rider']);
        $this->rider = RiderProfile::forceCreate([
            'user_id' => $this->riderUser->id, 'kyc_status' => 'verified', 'is_online' => true, 'tier' => 'gold', 'cod_deposit_balance' => 1000, 'cod_cap' => 500, 'points_balance' => 0,
        ]);
    }

    public function test_cod_order_runs_from_placement_to_paid_delivery(): void
    {
        $orderId = $this->placeCod(qty: 2);
        $order = Order::find($orderId);
        $this->assertSame('pending_approval', $order->status);
        $this->assertSame('450.00', number_format((float) $order->total, 2, '.', ''));
        $this->assertSame(1, DB::table('quota_locks')->where('order_id', $orderId)->count());
        // The licence locks mid-order: this in-flight order must still be accepted, cooked, tracked and delivered.
        DB::table('tenant_licenses')->update(['status' => 'read_only_locked']);

        $this->as($this->manager)->postJson("/api/v1/manager/orders/{$orderId}/accept")->assertOk()->assertJsonPath('status', 'accepted');

        $this->as($this->riderUser);
        $this->getJson('/api/v1/rider/gigs')->assertOk()->assertJsonPath('orders.0.order_id', $orderId);
        $this->postJson("/api/v1/rider/orders/{$orderId}/claim")->assertOk();
        $pin = $this->getJson("/api/v1/rider/orders/{$orderId}")->assertOk()->json('pickup_pin');
        $this->postJson("/api/v1/rider/orders/{$orderId}/location", self::DROP)->assertStatus(422);

        $this->as($this->kitchen);
        $this->postJson("/api/v1/kitchen/orders/{$orderId}/status", ['status' => 'preparing'])->assertOk();
        $this->postJson("/api/v1/kitchen/orders/{$orderId}/status", ['status' => 'ready_for_pickup'])->assertOk();
        $this->postJson("/api/v1/kitchen/orders/{$orderId}/handover", ['pin' => $pin === '0000' ? '1111' : '0000'])->assertStatus(422);
        $this->postJson("/api/v1/kitchen/orders/{$orderId}/handover", ['pin' => $pin])->assertOk()->assertJsonPath('status', 'out_for_delivery');

        $this->as($this->riderUser)->postJson("/api/v1/rider/orders/{$orderId}/location", ['lat' => 23.79, 'lng' => 90.41, 'heading' => 90, 'speed' => 18.5])
            ->assertNoContent();
        $this->assertSame(1, DB::table('order_gps_pings')->where('order_id', $orderId)->count());
        // Within the 15s history window: latest moves, no new ping.
        $this->postJson("/api/v1/rider/orders/{$orderId}/location", ['lat' => 23.795, 'lng' => 90.41])->assertNoContent();
        $this->assertSame(1, DB::table('order_gps_pings')->where('order_id', $orderId)->count());
        $this->travel(16)->seconds();
        $this->postJson("/api/v1/rider/orders/{$orderId}/location", ['lat' => 23.79, 'lng' => 90.41, 'heading' => 90, 'speed' => 18.5])->assertNoContent();
        $this->assertSame(2, DB::table('order_gps_pings')->where('order_id', $orderId)->count());

        $this->as($this->customer)->getJson("/api/v1/orders/{$orderId}/tracking")
            ->assertOk()->assertJsonPath('status', 'out_for_delivery')->assertJsonPath('rider_location.lat', 23.79)
            ->assertJsonPath('eta_minutes', 30)->assertJsonPath('maps_provider', 'osm');
        $this->as(User::factory()->create(['role' => 'customer']))->getJson("/api/v1/orders/{$orderId}/tracking")->assertNotFound();

        $this->as($this->riderUser);
        $this->postJson("/api/v1/rider/orders/{$orderId}/deliver", ['lat' => 23.80, 'lng' => 90.42])->assertStatus(422);
        $this->postJson("/api/v1/rider/orders/{$orderId}/deliver", ['lat' => 23.7812, 'lng' => 90.4163])
            ->assertOk()->assertJsonPath('status', 'delivered')->assertJsonPath('sla_result', 'on_time');

        // Gold 1.2x: (50 + 20) * 1.2 = 84.
        $commission = JournalEntry::where('event', 'rider_commission')->first();
        $this->assertEquals(84.0, $commission->lines->where('account_code', 'rider_earnings_payable')->sum('credit'));
        $this->assertSame(10, (int) $this->rider->refresh()->points_balance);
        $this->assertDatabaseHas('payments', ['order_id' => $orderId, 'method' => 'cod', 'status' => 'approved']);
        $this->assertSame(1, JournalEntry::where('event', 'order_paid')->count());
        $this->assertSame(0, DB::table('order_gps_latest')->count());
        Queue::assertPushed(SendCustomerPush::class);

        $this->as($this->customer)->getJson("/api/v1/orders/{$orderId}/tracking")
            ->assertJsonPath('rider_location', null)->assertJsonPath('delivery_otp', null);
    }

    public function test_late_drop_with_otp_pays_late_fee_without_points(): void
    {
        $orderId = $this->readyAndPickedUp();
        $otp = Order::find($orderId)->delivery_otp;
        $this->travel(45)->minutes();

        $this->as($this->riderUser)->postJson("/api/v1/rider/orders/{$orderId}/deliver", ['lat' => 23.9, 'lng' => 90.5, 'otp' => $otp])
            ->assertOk()->assertJsonPath('sla_result', 'late');

        $commission = JournalEntry::where('event', 'rider_commission')->first();
        $this->assertEquals(36.0, $commission->lines->where('account_code', 'rider_earnings_payable')->sum('credit'));
        $this->assertSame(0, (int) $this->rider->refresh()->points_balance);
    }

    public function test_gig_feed_hides_cod_beyond_rider_cash_cap(): void
    {
        $this->rider->forceFill(['cod_cap' => 300])->save();
        $orderId = $this->placeCod(qty: 2);
        $this->as($this->manager)->postJson("/api/v1/manager/orders/{$orderId}/accept");

        $this->as($this->riderUser)->getJson('/api/v1/rider/gigs')->assertOk()->assertJsonCount(0, 'orders');
        $this->postJson("/api/v1/rider/orders/{$orderId}/claim")->assertStatus(422);
    }

    public function test_rider_status_online_toggle_and_gig_payout(): void
    {
        $orderId = $this->placeCod(qty: 1);
        $this->as($this->manager)->postJson("/api/v1/manager/orders/{$orderId}/accept");
        $this->as($this->riderUser);

        $this->getJson('/api/v1/rider/me')->assertOk()->assertJsonPath('kyc_status', 'verified')->assertJsonPath('cod_headroom', '500.00')
            ->assertJsonPath('tier', 'gold')->assertJsonPath('active_orders', []);
        // Gold 1.2x of Gulshan base 50 + bonus 20.
        $this->getJson('/api/v1/rider/gigs')->assertOk()->assertJsonPath('orders.0.zone', 'Gulshan')
            ->assertJsonPath('orders.0.payout_base', '60.00')->assertJsonPath('orders.0.payout_on_time_bonus', '24.00')->assertJsonPath('orders.0.on_time_points', 10);

        $this->postJson('/api/v1/rider/online', ['online' => false])->assertOk()->assertJsonPath('is_online', false);
        $this->getJson('/api/v1/rider/gigs')->assertJsonCount(0, 'orders');
        $this->postJson("/api/v1/rider/orders/{$orderId}/claim")->assertStatus(422);

        $this->postJson('/api/v1/rider/online', ['online' => true]);
        $this->postJson("/api/v1/rider/orders/{$orderId}/claim")->assertOk();
        $this->getJson('/api/v1/rider/me')->assertJsonPath('active_orders.0.order_id', $orderId)->assertJsonPath('cod_headroom', '250.00');
        $this->getJson("/api/v1/rider/orders/{$orderId}")->assertJsonPath('customer_phone', $this->customer->phone)->assertJsonPath('sla_minutes', 30);

        $this->rider->forceFill(['kyc_status' => 'pending'])->save();
        $this->getJson('/api/v1/rider/me')->assertOk()->assertJsonPath('kyc_status', 'pending')->assertJsonPath('active_orders', []);
        $this->getJson('/api/v1/rider/gigs')->assertForbidden();
    }

    public function test_rider_redeems_points_for_a_zero_taka_meal(): void
    {
        $this->rider->forceFill(['points_balance' => 250])->save();

        $this->as($this->riderUser)->postJson('/api/v1/rider/rewards/redeem', ['menu_item_id' => $this->itemId])
            ->assertCreated()->assertJsonPath('label', 'RIDER MEAL - REDEEMED BY POINTS')->assertJsonPath('status', 'accepted');

        $order = Order::where('mode', 'rider_reward')->first();
        $this->assertEquals(0.0, (float) $order->total);
        $this->assertSame(50, (int) $this->rider->refresh()->points_balance);
        $this->assertSame(1, JournalEntry::where('event', 'rider_meal_redemption')->count());
        $this->assertEquals(9.75, (float) DB::table('raw_ingredients')->value('current_qty'));

        $this->postJson('/api/v1/rider/rewards/redeem', ['menu_item_id' => $this->itemId])->assertStatus(422);
    }

    public function test_kitchen_and_rider_routes_reject_other_roles(): void
    {
        $this->as($this->customer);
        $this->getJson('/api/v1/kitchen/prep-sheet')->assertForbidden();
        $this->getJson('/api/v1/rider/gigs')->assertForbidden();
    }

    public function test_cooking_uses_stock_once_and_counter_pickup_posts_the_cash(): void
    {
        $orderId = $this->readyAndPickedUp();
        // 0.25 kg rice for one biryani, taken when the kitchen marks it ready; COGS 0.25 * 100.
        $this->assertEquals(9.75, (float) DB::table('raw_ingredients')->value('current_qty'));
        $this->assertSame(1, JournalEntry::where('event', 'bom_cogs')->count());
        $this->as($this->manager)->postJson("/api/v1/manager/orders/{$orderId}/bom/deduct")->assertNoContent();
        $this->assertEquals(9.75, (float) DB::table('raw_ingredients')->value('current_qty'), 'second deduction must be a no-op');

        $pickupId = $this->as($this->customer)->postJson('/api/v1/orders', ['items' => [['menu_item_id' => $this->itemId, 'qty' => 2]], 'payment_method' => 'cod'])
            ->assertCreated()->json('order_id');
        $this->as($this->manager)->postJson("/api/v1/manager/orders/{$pickupId}/accept")->assertOk();
        $this->as($this->kitchen);
        foreach (['preparing', 'ready_for_pickup', 'delivered'] as $step) {
            $this->postJson("/api/v1/kitchen/orders/{$pickupId}/status", ['status' => $step])->assertOk()->assertJsonPath('status', $step);
        }
        $this->assertDatabaseHas('payments', ['order_id' => $pickupId, 'status' => 'approved', 'approved_by' => $this->kitchen->id]);
        $paid = JournalEntry::where('event', 'order_paid')->latest('id')->first();
        $this->assertEquals(400.0, $paid->lines->where('account_code', 'cash')->sum('debit'));
        $this->assertEquals(9.25, (float) DB::table('raw_ingredients')->value('current_qty'));
        $this->postJson("/api/v1/kitchen/orders/{$orderId}/status", ['status' => 'delivered'])->assertStatus(422); // a delivery order
    }

    private function placeCod(int $qty): int
    {
        return $this->as($this->customer)->postJson('/api/v1/orders', [
            'items' => [['menu_item_id' => $this->itemId, 'qty' => $qty]], 'payment_method' => 'cod',
            'delivery_zone_id' => $this->zoneId, 'drop_lat' => self::DROP['lat'], 'drop_lng' => self::DROP['lng'],
        ])->assertCreated()->json('order_id');
    }

    private function readyAndPickedUp(): int
    {
        $orderId = $this->placeCod(qty: 1);
        $this->as($this->manager)->postJson("/api/v1/manager/orders/{$orderId}/accept");
        $this->as($this->riderUser)->postJson("/api/v1/rider/orders/{$orderId}/claim");
        $this->as($this->kitchen);
        $this->postJson("/api/v1/kitchen/orders/{$orderId}/status", ['status' => 'preparing']);
        $this->postJson("/api/v1/kitchen/orders/{$orderId}/status", ['status' => 'ready_for_pickup']);
        $this->postJson("/api/v1/kitchen/orders/{$orderId}/handover", ['pin' => Order::find($orderId)->pickup_pin])->assertOk();

        return $orderId;
    }

    private function as(User $user): static
    {
        Sanctum::actingAs($user);

        return $this;
    }
}
