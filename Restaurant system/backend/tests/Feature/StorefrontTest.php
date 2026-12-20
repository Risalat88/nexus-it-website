<?php

namespace Tests\Feature;

use App\Jobs\SendCustomerPush;
use App\Jobs\SendSms;
use App\Models\JournalEntry;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use App\Services\InventoryQuotaService;
use App\Services\RestaurantLedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StorefrontTest extends TestCase
{
    use RefreshDatabase;

    private int $biryani;

    private int $bowl;

    private int $chicken;

    private int $zone;

    private array $groups;

    protected function setUp(): void
    {
        parent::setUp();
        $a = DB::table('virtual_brands')->insertGetId(['name' => 'Biryani Box', 'slug' => 'biryani-box']);
        $b = DB::table('virtual_brands')->insertGetId(['name' => 'Fit Bowls', 'slug' => 'fit-bowls']);
        $this->biryani = DB::table('menu_items')->insertGetId(['virtual_brand_id' => $a, 'name' => 'Biryani', 'price' => 200, 'kcal' => 700, 'protein_g' => 25]);
        $this->bowl = DB::table('menu_items')->insertGetId(['virtual_brand_id' => $b, 'name' => 'Build a Bowl', 'price' => 150, 'is_combo' => true]);
        $rice = DB::table('menu_items')->insertGetId(['virtual_brand_id' => $b, 'name' => 'Rice', 'price' => 0, 'kcal' => 200, 'protein_g' => 4]);
        $this->chicken = DB::table('menu_items')->insertGetId(['virtual_brand_id' => $b, 'name' => 'Chicken', 'price' => 0, 'kcal' => 250, 'protein_g' => 30]);
        $base = DB::table('combo_groups')->insertGetId(['menu_item_id' => $this->bowl, 'name' => 'Base', 'min_select' => 1, 'max_select' => 1]);
        $protein = DB::table('combo_groups')->insertGetId(['menu_item_id' => $this->bowl, 'name' => 'Protein', 'min_select' => 1, 'max_select' => 1]);
        $this->groups = [
            'rice' => DB::table('combo_options')->insertGetId(['combo_group_id' => $base, 'menu_item_id' => $rice]),
            'chicken' => DB::table('combo_options')->insertGetId(['combo_group_id' => $protein, 'menu_item_id' => $this->chicken, 'extra_price' => 40]),
        ];
        app(InventoryQuotaService::class)->publishQuotas(today()->toDateString(), [$this->biryani => 3, $this->bowl => 10]);
        $this->zone = DB::table('delivery_zones')->insertGetId(['name' => 'Gulshan', 'radius_km' => 3, 'sla_minutes' => 30, 'base_fee' => 50]);
    }

    public function test_each_throttled_route_has_its_own_budget(): void
    {
        config(['system.setup_type' => 'hybrid']);
        foreach (range(1, 6) as $i) {
            $this->postJson('/api/v1/desk/login', ['login' => "nobody{$i}@nexis.test", 'password' => 'x']);
        }
        $this->postJson('/api/v1/auth/otp', ['phone' => '01712345678'])->assertStatus(202); // a busy front desk must not lock customers out
    }

    public function test_phone_otp_signs_in_a_customer_and_rejects_wrong_codes(): void
    {
        Bus::fake();
        $this->postJson('/api/v1/auth/otp', ['phone' => '12345'])->assertStatus(422);
        $this->postJson('/api/v1/auth/otp', ['phone' => '01711000000'])->assertStatus(202);

        $code = null;
        Bus::assertDispatchedAfterResponse(SendSms::class, function (SendSms $job) use (&$code) {
            preg_match('/\d{6}/', $job->message, $m);
            $code = $m[0];

            return $job->phone === '01711000000';
        });

        $wrong = $code === '000000' ? '111111' : '000000';
        $this->postJson('/api/v1/auth/otp/verify', ['phone' => '01711000000', 'code' => $wrong])->assertStatus(422);
        $token = $this->postJson('/api/v1/auth/otp/verify', ['phone' => '01711000000', 'code' => $code])->assertOk()->json('token');
        $this->postJson('/api/v1/auth/otp/verify', ['phone' => '01711000000', 'code' => $code])->assertStatus(422); // single use

        $this->withToken($token)->getJson('/api/v1/me')->assertOk()->assertJsonPath('user.phone', '01711000000');
        $this->assertSame('customer', User::where('phone', '01711000000')->value('role'));

        User::factory()->create(['role' => 'manager', 'phone' => '01811000000']);
        $this->postJson('/api/v1/auth/otp', ['phone' => '01811000000'])->assertStatus(202);
        Bus::assertDispatchedAfterResponse(SendSms::class, function (SendSms $job) use (&$code) {
            preg_match('/\d{6}/', $job->message, $m);
            $code = $m[0];

            return $job->phone === '01811000000';
        });
        $this->postJson('/api/v1/auth/otp/verify', ['phone' => '01811000000', 'code' => $code])->assertForbidden();

        User::factory()->create(['role' => 'rider', 'phone' => '01611000000']);
        $this->postJson('/api/v1/auth/otp', ['phone' => '01611000000'])->assertStatus(202);
        Bus::assertDispatchedAfterResponse(SendSms::class, function (SendSms $job) use (&$code) {
            preg_match('/\d{6}/', $job->message, $m);
            $code = $m[0];

            return $job->phone === '01611000000';
        });
        $this->postJson('/api/v1/auth/otp/verify', ['phone' => '01611000000', 'code' => $code])->assertOk()->assertJsonPath('user.role', 'rider');
    }

    public function test_menu_lists_quota_badges_nutrition_and_combo_groups(): void
    {
        $items = collect($this->getJson('/api/v1/menu/availability')->assertOk()->json('items'))->keyBy('menu_item_id');

        $this->assertSame(['Biryani Box', 3, false, 700], [$items[$this->biryani]['brand'], $items[$this->biryani]['remaining_qty'], $items[$this->biryani]['sold_out'], $items[$this->biryani]['kcal']]);
        $this->assertSame(['Base', 'Protein'], array_column($items[$this->bowl]['combo_groups'], 'name'));
        $this->assertSame(['Chicken', '40.00', 30], array_values(array_intersect_key($items[$this->bowl]['combo_groups'][1]['options'][0], array_flip(['name', 'extra_price', 'protein_g']))));
        $this->assertFalse($items->has($this->chicken)); // not published today
    }

    public function test_multi_brand_basket_validates_combos_and_splits_revenue_by_brand(): void
    {
        Sanctum::actingAs($customer = User::factory()->create(['role' => 'customer']));
        $order = fn (array $options) => $this->postJson('/api/v1/orders', [
            'items' => [['menu_item_id' => $this->biryani, 'qty' => 1], ['menu_item_id' => $this->bowl, 'qty' => 2, 'combo_option_ids' => $options]],
            'payment_method' => 'cod', 'delivery_zone_id' => $this->zone, 'drop_lat' => 23.78, 'drop_lng' => 90.41,
        ]);

        $order([$this->groups['rice']])->assertStatus(422);                              // protein missing
        $order([$this->groups['rice'], $this->groups['chicken'], 999])->assertStatus(422); // foreign option
        $id = $order([$this->groups['rice'], $this->groups['chicken']])->assertCreated()->assertJsonPath('total', '630.00')->json('order_id');

        $o = Order::find($id);
        $bowlBrand = DB::table('menu_items')->where('id', $this->bowl)->value('virtual_brand_id');
        $this->assertSame($bowlBrand, $o->virtual_brand_id); // 380 of food beats 200

        $payment = Payment::forceCreate(['order_id' => $id, 'method' => 'cod', 'amount' => $o->total, 'status' => 'approved', 'approved_at' => now()]);
        $entry = app(RestaurantLedgerService::class)->postOrderPaid($o, $payment);
        $revenue = $entry->lines->where('account_code', 'food_sales_revenue')->mapWithKeys(fn ($l) => [$l->cost_center_brand_id => (float) $l->credit]);
        $biryaniBrand = DB::table('menu_items')->where('id', $this->biryani)->value('virtual_brand_id');
        $this->assertEquals([$biryaniBrand => 200.0, $bowlBrand => 430.0], $revenue->all());
        $this->assertTrue(app(RestaurantLedgerService::class)->verifyChain());

        $this->getJson('/api/v1/orders')->assertOk()->assertJsonPath('orders.0.id', $id);
        $this->getJson("/api/v1/orders/{$id}/tracking")->assertOk()->assertJsonPath('drop.lat', 23.78)->assertJsonPath('timeline.accepted', null);
        $this->assertNotNull($this->getJson("/api/v1/orders/{$id}/tracking")->json('timeline.placed'));
    }

    public function test_plan_rotation_discount_and_smart_prompt_data(): void
    {
        Sanctum::actingAs($customer = User::factory()->create(['role' => 'customer']));
        $second = DB::table('menu_items')->insertGetId(['virtual_brand_id' => DB::table('menu_items')->where('id', $this->biryani)->value('virtual_brand_id'), 'name' => 'Kacchi', 'price' => 300]);

        $res = $this->postJson('/api/v1/subscriptions', [
            'menu_item_ids' => [$this->biryani, $second], 'plan_days' => 20, 'plan_type' => 'lunch', 'start_date' => today()->addDays(2)->toDateString(),
        ])->assertCreated()->assertJsonPath('price', '4125.00'); // 10*200 + 10*300 = 5000, less 17.5%
        $this->postJson('/api/v1/subscriptions', [
            'menu_item_ids' => [$this->biryani, $this->chicken], 'plan_days' => 15, 'plan_type' => 'lunch', 'start_date' => today()->addDays(2)->toDateString(),
        ])->assertStatus(422); // two brands

        $days = $this->getJson("/api/v1/subscriptions/{$res->json('subscription_id')}/calendar")->assertOk()->json('days');
        $this->assertSame([$this->biryani, $second, $this->biryani], array_map(fn ($d) => $d['menu'][0]['menu_item_id'], array_slice($days, 0, 3)));

        foreach ([1, 2, 3] as $i) {
            Order::forceCreate(['customer_id' => $customer->id, 'virtual_brand_id' => DB::table('virtual_brands')->value('id'), 'mode' => 'on_demand', 'status' => 'delivered', 'created_at' => now()->startOfWeek()->setTime(12, $i)]);
        }
        $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('lunch_orders_this_week', 3)->assertJsonPath('plan_discounts.30', 0.2);
    }

    public function test_push_subscription_and_sms_fallback(): void
    {
        Sanctum::actingAs($customer = User::factory()->create(['role' => 'customer', 'phone' => '01911000000']));
        $sub = ['endpoint' => 'https://push.example.test/abc', 'keys' => ['p256dh' => 'key', 'auth' => 'secret']];
        $this->postJson('/api/v1/push/subscribe', $sub)->assertNoContent();
        $this->postJson('/api/v1/push/subscribe', $sub)->assertNoContent();
        $this->postJson('/api/v1/push/subscribe', ['endpoint' => 'http://insecure.test'] + $sub)->assertStatus(422);
        $this->assertSame(1, DB::table('push_subscriptions')->count());

        Bus::fake([SendSms::class]);
        config(['system.vapid.public_key' => null]); // no VAPID keys yet: falls back to SMS
        (new SendCustomerPush($customer->id, 'Your rider is on the way'))->handle();
        Bus::assertDispatchedSync(SendSms::class, fn (SendSms $j) => $j->phone === '01911000000');
    }

    public function test_storefront_pages_and_manifest_render(): void
    {
        foreach (['/', '/login', '/checkout', '/orders/5', '/plans/3'] as $page) {
            $this->get($page)->assertOk()->assertSee('/manifest.json', false);
        }
        $this->get('/manifest.json')->assertOk()->assertJsonPath('display', 'standalone')->assertJsonPath('name', config('app.name'));
    }
}
