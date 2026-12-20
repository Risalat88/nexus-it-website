<?php

namespace Tests\Feature;

use App\Models\JournalEntry;
use App\Models\Order;
use App\Models\User;
use App\Services\InventoryQuotaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DeskTest extends TestCase
{
    use RefreshDatabase;

    private int $itemId;

    private int $zoneId;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        config(['system.setup_type' => 'hybrid']);
        $brandId = DB::table('virtual_brands')->insertGetId(['name' => 'Biryani Box', 'slug' => 'biryani-box']);
        $this->itemId = DB::table('menu_items')->insertGetId(['virtual_brand_id' => $brandId, 'name' => 'Biryani', 'price' => 200]);
        $rice = DB::table('raw_ingredients')->insertGetId(['name' => 'Rice', 'unit' => 'kg', 'current_qty' => 10, 'low_stock_threshold' => 1, 'avg_cost' => 100]);
        DB::table('recipe_bom_lines')->insert(['menu_item_id' => $this->itemId, 'raw_ingredient_id' => $rice, 'qty' => 0.25, 'wastage_pct' => 0]);
        app(InventoryQuotaService::class)->publishQuotas(today()->toDateString(), [$this->itemId => 10]);
        $this->zoneId = DB::table('delivery_zones')->insertGetId([
            'name' => 'Gulshan', 'radius_km' => 3, 'sla_minutes' => 30, 'base_fee' => 50, 'on_time_bonus' => 20, 'late_base_fee' => 30,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->manager = User::factory()->create(['role' => 'manager', 'email' => 'm@nexis.test', 'password' => 'secret-pass']);
    }

    public function test_staff_login_only_in_hybrid_and_only_for_staff(): void
    {
        User::factory()->create(['role' => 'customer', 'email' => 'c@nexis.test', 'password' => 'secret-pass']);
        $this->postJson('/api/v1/desk/login', ['login' => 'c@nexis.test', 'password' => 'secret-pass'])->assertStatus(422);
        $this->postJson('/api/v1/desk/login', ['login' => 'm@nexis.test', 'password' => 'wrong'])->assertStatus(422);

        $res = $this->postJson('/api/v1/desk/login', ['login' => 'm@nexis.test', 'password' => 'secret-pass'])->assertOk()->assertJsonPath('user.role', 'manager');
        $this->assertSame(['desk', 'trxid:approve'], $this->manager->tokens()->first()->abilities);
        $this->assertNotEmpty($res->json('token'));

        config(['system.setup_type' => 'mobile_only']);
        $this->postJson('/api/v1/desk/login', ['login' => 'm@nexis.test', 'password' => 'secret-pass'])->assertNotFound();
    }

    public function test_sync_and_field_level_merge_writes(): void
    {
        Sanctum::actingAs($this->manager, ['desk']);
        $this->travel(2)->seconds(); // the cursor is inclusive, so rows changed in the cursor's own second come again
        $sync = $this->getJson('/api/v1/desk/sync')->assertOk();
        $this->assertSame('Gulshan', $sync->json('tables.delivery_zones.0.name'));
        $this->assertSame(10, $sync->json('tables.daily_quotas.0.on_demand_qty'));
        $cursor = $sync->json('cursor');
        $this->getJson('/api/v1/desk/sync?since='.urlencode($cursor))->assertJsonCount(0, 'tables.delivery_zones');

        $url = "/api/v1/desk/records/delivery_zones/{$this->zoneId}";
        $this->patchJson($url, ['changes' => ['sla_minutes' => ['base' => 30, 'value' => 35]]])->assertOk()
            ->assertJsonPath('row.sla_minutes', 35)->assertJsonPath('conflicts', []);
        // Another PC still holds base 30: its SLA edit conflicts, its untouched-on-server fee edit lands.
        $this->patchJson($url, ['changes' => ['sla_minutes' => ['base' => 30, 'value' => 40], 'base_fee' => ['base' => '50.00', 'value' => 55]]])->assertOk()
            ->assertJsonPath('row.sla_minutes', 35)->assertJsonPath('conflicts.0.field', 'sla_minutes')->assertJsonPath('conflicts.0.theirs', 35);
        $this->assertEquals(55, DB::table('delivery_zones')->value('base_fee'));
        $this->getJson('/api/v1/desk/sync?since='.urlencode($cursor))->assertJsonCount(1, 'tables.delivery_zones');

        $this->patchJson($url, ['changes' => ['name' => ['base' => 'Gulshan', 'value' => 'X']]])->assertStatus(422);
        $this->patchJson($url, ['changes' => ['sla_minutes' => ['base' => 35, 'value' => 1]]])->assertStatus(422);
        $this->patchJson('/api/v1/desk/records/journal_lines/1', ['changes' => ['debit' => ['base' => 0, 'value' => 1]]])->assertNotFound();

        Sanctum::actingAs(User::factory()->create(['role' => 'cashier']), ['desk']);
        $this->patchJson($url, ['changes' => ['sla_minutes' => ['base' => 35, 'value' => 40]]])->assertForbidden();
        $this->getJson('/api/v1/desk/sync')->assertOk()->assertJsonMissingPath('tables.delivery_zones');
    }

    public function test_mobile_only_phone_gets_riders_stations_and_kitchen_logs_wastage(): void
    {
        config(['system.setup_type' => 'mobile_only']);
        $riderUser = User::factory()->create(['role' => 'rider', 'name' => 'Rafi']);
        $riderId = DB::table('rider_profiles')->insertGetId(['user_id' => $riderUser->id, 'kyc_status' => 'verified', 'cod_deposit_balance' => 2000, 'cod_cap' => 1500]);
        DB::table('orders')->insert(['virtual_brand_id' => DB::table('virtual_brands')->value('id'), 'mode' => 'on_demand', 'status' => 'out_for_delivery',
            'payment_method' => 'cod', 'total' => 450, 'rider_profile_id' => $riderId, 'created_at' => now(), 'updated_at' => now()]);
        $token = $this->postJson('/api/v1/auth/staff/login', ['login' => 'm@nexis.test', 'password' => 'secret-pass'])->json('token');

        $this->withToken($token)->patchJson("/api/v1/desk/records/menu_items/{$this->itemId}", ['changes' => ['station' => ['base' => null, 'value' => 'wok']]])->assertOk();
        $sync = $this->withToken($token)->getJson('/api/v1/desk/sync')->assertOk();
        $this->assertSame('wok', $sync->json('tables.menu_items.0.station'));
        $this->assertSame(['Rafi', 450.0], [$sync->json('tables.riders.0.name'), (float) $sync->json('tables.riders.0.cod_today')]);

        $this->app['auth']->forgetGuards();
        Sanctum::actingAs(User::factory()->create(['role' => 'kitchen']));
        $rice = DB::table('raw_ingredients')->value('id');
        $this->postJson('/api/v1/kitchen/wastage', ['raw_ingredient_id' => $rice, 'qty' => 0.5, 'reason' => 'Burnt'])->assertCreated();
        $this->assertEquals(9.5, (float) DB::table('raw_ingredients')->value('current_qty'));
    }

    public function test_sync_sees_quota_and_sold_out_changes_and_pages_big_days(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'cashier']), ['desk']);
        $this->travel(2)->seconds();
        $cursor = $this->getJson('/api/v1/desk/sync')->assertOk()->json('cursor');
        $this->travel(2)->seconds();
        $this->postJson('/api/v1/desk/dine-in', ['client_ref' => (string) Str::uuid(), 'table' => '1', 'items' => [['menu_item_id' => $this->itemId, 'qty' => 1]]])->assertCreated();
        $this->getJson('/api/v1/desk/sync?since='.urlencode($cursor))->assertJsonPath('tables.daily_quotas.0.on_demand_qty', 9);

        $this->travel(2)->seconds();
        DB::table('raw_ingredients')->update(['current_qty' => 0]);
        app(InventoryQuotaService::class)->checkAlarms();
        $menu = $this->getJson('/api/v1/desk/sync?since='.urlencode($cursor))->json('tables.menu_items');
        $this->assertTrue((bool) collect($menu)->firstWhere('id', $this->itemId)['is_sold_out']);

        $brand = DB::table('menu_items')->value('virtual_brand_id');
        DB::table('orders')->insert(array_map(fn ($i) => ['virtual_brand_id' => $brand, 'mode' => 'dine_in', 'status' => 'accepted',
            'created_at' => now(), 'updated_at' => now()->addSeconds($i)], range(1, 501)));
        $page = $this->getJson('/api/v1/desk/sync?since='.urlencode($cursor))->assertJsonCount(500, 'tables.orders');
        $rest = $this->getJson('/api/v1/desk/sync?since='.urlencode($page->json('cursor')))->json('tables.orders');
        $seen = collect($page->json('tables.orders'))->pluck('id')->merge(collect($rest)->pluck('id'))->unique();
        $this->assertSame(502, $seen->count(), 'every order must arrive across the two pages');
    }

    public function test_dine_in_fire_retry_and_cash_settle(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'cashier']), ['desk']);
        $ref = (string) Str::uuid();
        $body = ['client_ref' => $ref, 'table' => '4', 'items' => [['menu_item_id' => $this->itemId, 'qty' => 2]]];

        $id = $this->postJson('/api/v1/desk/dine-in', $body)->assertCreated()->assertJsonPath('status', 'accepted')->json('order_id');
        $this->postJson('/api/v1/desk/dine-in', $body)->assertOk()->assertJsonPath('order_id', $id);
        $this->assertSame(1, Order::count());
        $this->assertSame('Table 4', Order::find($id)->label);
        $this->assertSame(8, (int) DB::table('daily_quotas')->value('on_demand_qty'));
        $this->getJson('/api/v1/desk/sync')->assertOk()->assertJsonPath('tables.orders.0.client_ref', $ref)
            ->assertJsonPath('tables.orders.0.items.0.qty', 2)->assertJsonPath('tables.orders.0.payment', null)
            ->assertJsonPath('tables.orders.0.kot_requested_at', fn ($v) => is_string($v) && str_contains($v, 'T'));

        $this->postJson('/api/v1/desk/dine-in/settle', ['client_refs' => [$ref, (string) Str::uuid()]])->assertStatus(409);
        $this->postJson('/api/v1/desk/dine-in/settle', ['client_refs' => [$ref]])->assertOk()->assertJsonPath('orders.0.status', 'delivered');
        $this->postJson('/api/v1/desk/dine-in/settle', ['client_refs' => [$ref]])->assertOk();

        $paid = JournalEntry::where('event', 'order_paid')->sole();
        $this->assertEquals(400, $paid->lines->where('account_code', 'cash')->sum('debit'));
        $this->assertEquals(9.5, (float) DB::table('raw_ingredients')->value('current_qty'));
    }

    public function test_manager_pin_void_reverses_entry_and_owner_pnl_nets_it(): void
    {
        User::factory()->create(['role' => 'manager', 'manager_pin_hash' => Hash::make('2468')]);
        Sanctum::actingAs(User::factory()->create(['role' => 'cashier']), ['desk']);
        $ref = (string) Str::uuid();
        $this->postJson('/api/v1/desk/dine-in', ['client_ref' => $ref, 'table' => '2', 'items' => [['menu_item_id' => $this->itemId, 'qty' => 1]]]);
        $this->postJson('/api/v1/desk/dine-in/settle', ['client_refs' => [$ref]]);
        $paidId = JournalEntry::where('event', 'order_paid')->value('id');

        $owner = User::factory()->create(['role' => 'owner']);
        Sanctum::actingAs($owner, ['desk']);
        $this->getJson('/api/v1/desk/reports/pnl')->assertOk()->assertJsonPath('totals.income', 200)
            ->assertJsonPath('by_brand.0.name', 'Biryani Box')->assertJsonPath('chain_ok', true);

        Sanctum::actingAs($this->manager, ['desk']);
        $this->getJson('/api/v1/desk/journal')->assertOk()->assertJsonPath('entries.0.reversed', false);
        $url = "/api/v1/desk/journal/{$paidId}/reverse";
        $this->postJson($url, ['pin' => '1111', 'reason' => 'Wrong table'])->assertStatus(422);
        $this->postJson($url, ['pin' => '2468', 'reason' => 'Wrong table'])->assertCreated();
        $this->postJson($url, ['pin' => '2468', 'reason' => 'Again'])->assertStatus(422);
        $this->assertSame('voided', Order::where('client_ref', $ref)->value('status'));
        $this->assertDatabaseHas('payments', ['status' => 'refunded']);

        Sanctum::actingAs($owner, ['desk']);
        $this->getJson('/api/v1/desk/reports/pnl')->assertJsonPath('totals.income', 0)->assertJsonPath('chain_ok', true);
        Sanctum::actingAs($this->manager, ['desk']);
        $this->getJson('/api/v1/desk/reports/pnl')->assertForbidden();
    }
}
