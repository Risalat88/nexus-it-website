<?php

namespace Tests\Feature;

use App\Contracts\MfsGateway;
use App\Models\JournalEntry;
use App\Models\MfsPersonalSim;
use App\Models\Order;
use App\Models\User;
use App\Services\InventoryQuotaService;
use App\Services\Payments\OfficialApiGateway;
use App\Services\Payments\TrxIdGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use LogicException;
use Tests\TestCase;

class MfsTrxIdTest extends TestCase
{
    use RefreshDatabase;

    private int $brandId;

    private int $itemId;

    private MfsPersonalSim $simA;

    private MfsPersonalSim $simB;

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();
        config(['payments.mfs_mode' => 'trxid']);
        $this->customer = User::factory()->create(['role' => 'customer']);
        $this->brandId = DB::table('virtual_brands')->insertGetId(['name' => 'Biryani Box', 'slug' => 'biryani-box']);
        $this->itemId = DB::table('menu_items')->insertGetId(['virtual_brand_id' => $this->brandId, 'name' => 'Biryani', 'price' => 250]);
        app(InventoryQuotaService::class)->publishQuotas(today()->toDateString(), [$this->itemId => 5]);
        $month = now()->format('Y-m');
        $this->simA = MfsPersonalSim::forceCreate(['provider' => 'bkash', 'number' => '01711111111', 'monthly_cap' => 1000, 'month_used' => 790, 'usage_month' => $month]);
        $this->simB = MfsPersonalSim::forceCreate(['provider' => 'bkash', 'number' => '01722222222', 'monthly_cap' => 1000, 'month_used' => 0, 'usage_month' => $month]);
    }

    public function test_rotator_switches_at_80_percent_and_resets_monthly(): void
    {
        $gateway = app(TrxIdGateway::class);
        $this->assertTrue($gateway->activeSim('bkash')->is($this->simA));

        $this->simA->forceFill(['month_used' => 800])->save();
        $this->assertTrue($gateway->activeSim('bkash')->is($this->simB));

        $this->simA->forceFill(['usage_month' => now()->subMonth()->format('Y-m')])->save();
        $this->assertTrue($gateway->activeSim('bkash')->is($this->simA));
    }

    public function test_checkout_locks_quota_and_allows_one_pending_payment_per_phone(): void
    {
        $order = $this->order();

        $first = $this->asCustomer()->postJson('/api/v1/checkout/mfs', ['order_id' => $order->id, 'provider' => 'bkash', 'phone' => '01899999999'])
            ->assertCreated()
            ->assertJsonPath('send_to', '01711111111')
            ->assertJsonPath('amount', '250.00')
            ->assertJsonPath('note', fn ($note) => str_contains($note, 'Send Money'));
        $this->assertSame(1, DB::table('quota_locks')->where('order_id', $order->id)->count());

        $this->asCustomer()->postJson('/api/v1/checkout/mfs', ['order_id' => $order->id, 'provider' => 'bkash', 'phone' => '01899999999'])
            ->assertCreated()->assertJsonPath('payment_id', $first->json('payment_id'));
        $this->asCustomer()->postJson('/api/v1/checkout/mfs', ['order_id' => $this->order()->id, 'provider' => 'bkash', 'phone' => '01899999999'])
            ->assertConflict();
    }

    public function test_only_the_orders_customer_can_pay_it(): void
    {
        $order = $this->order();
        $this->postJson('/api/v1/checkout/mfs', ['order_id' => $order->id, 'provider' => 'bkash', 'phone' => '01899999999'])->assertUnauthorized();
        $stranger = User::factory()->create(['role' => 'customer']);
        $this->asCustomer($stranger)->postJson('/api/v1/checkout/mfs', ['order_id' => $order->id, 'provider' => 'bkash', 'phone' => '01866666666'])->assertNotFound();
        $this->assertSame(0, DB::table('payments')->count());

        $paymentId = $this->checkout($order, '01899999999');
        $this->asCustomer($stranger)->postJson("/api/v1/payments/{$paymentId}/trxid", ['phone' => '01899999999', 'trx_id' => 'BKX55555AB', 'sender_last4' => '9999'])->assertNotFound();
        $this->assertNull(DB::table('payments')->value('trx_id'));
    }

    public function test_manager_app_approval_enforces_exact_amount_and_posts_everything(): void
    {
        $order = $this->order();
        $paymentId = $this->checkout($order, '01899999999');
        $this->asCustomer()->postJson("/api/v1/payments/{$paymentId}/trxid", ['phone' => '01800000000', 'trx_id' => 'BKX12345AB', 'sender_last4' => '9999'])
            ->assertStatus(422);
        $this->asCustomer()->postJson("/api/v1/payments/{$paymentId}/trxid", ['phone' => '01899999999', 'trx_id' => 'bkx12345ab', 'sender_last4' => '9999'])
            ->assertOk();

        $manager = User::factory()->create(['role' => 'manager']);
        Sanctum::actingAs($manager, ['orders:read']);
        $this->postJson("/api/v1/manager/orders/{$order->id}/approve-trxid", ['received_amount' => '250.00'])->assertForbidden();

        Sanctum::actingAs($manager, ['trxid:approve']);
        DB::table('tenant_licenses')->update(['status' => 'read_only_locked']); // orders already in pending_approval can still be confirmed
        $this->postJson("/api/v1/manager/orders/{$order->id}/approve-trxid", ['received_amount' => '249.99'])->assertStatus(422);
        $this->postJson("/api/v1/manager/orders/{$order->id}/approve-trxid", ['received_amount' => '250.00'])
            ->assertOk()->assertJsonPath('status', 'approved');
        DB::table('tenant_licenses')->update(['status' => 'active']);

        $order->refresh();
        $this->assertSame('accepted', $order->status);
        $this->assertNotNull($order->kot_requested_at);
        $this->assertSame(0, (int) DB::table('daily_quotas')->where('menu_item_id', $this->itemId)->value('soft_locked_qty'));
        $this->assertSame(0, DB::table('quota_locks')->count());
        $this->assertEquals(1040.0, (float) $this->simA->refresh()->month_used);
        $this->assertSame(1, JournalEntry::where('event', 'order_paid')->count());

        // The same TrxID cannot be reused on another order.
        $other = $this->checkout($this->order(), '01877777777');
        $this->asCustomer()->postJson("/api/v1/payments/{$other}/trxid", ['phone' => '01877777777', 'trx_id' => 'BKX12345AB', 'sender_last4' => '7777'])
            ->assertConflict();
    }

    public function test_signed_sms_reader_auto_matches_but_manager_still_confirms(): void
    {
        config(['payments.sms_reader.secret' => 'test-secret']);
        $order = $this->order();
        $paymentId = $this->checkout($order, '01899999999');
        $this->asCustomer()->postJson("/api/v1/payments/{$paymentId}/trxid", ['phone' => '01899999999', 'trx_id' => 'BKX99999ZZ', 'sender_last4' => '9999']);

        $this->sms(['provider' => 'bkash', 'sim_number' => '01711111111', 'trx_id' => 'BKX99999ZZ', 'amount' => '250.00'], 'wrong-secret')
            ->assertUnauthorized();
        $this->sms(['provider' => 'bkash', 'sim_number' => '01711111111', 'trx_id' => 'BKX99999ZZ', 'amount' => '200.00'])
            ->assertOk()->assertJsonPath('reason', 'amount_mismatch');
        $this->sms(['provider' => 'bkash', 'sim_number' => '01711111111', 'trx_id' => 'BKX99999ZZ', 'amount' => '250.00'])
            ->assertOk()->assertJsonPath('matched', true);

        $this->assertDatabaseHas('payments', ['id' => $paymentId, 'status' => 'auto_matched']);
        $this->assertSame('pending_approval', $order->refresh()->status);

        Sanctum::actingAs(User::factory()->create(['role' => 'owner']), ['trxid:approve']);
        $this->postJson("/api/v1/manager/orders/{$order->id}/approve-trxid")->assertOk();
        $this->assertSame('accepted', $order->refresh()->status);
    }

    public function test_official_gateway_refuses_to_run_in_trxid_mode(): void
    {
        $this->assertInstanceOf(TrxIdGateway::class, app(MfsGateway::class));

        $this->expectException(LogicException::class);
        app(OfficialApiGateway::class)->checkout($this->order(), 'bkash', '01899999999');
    }

    public function test_manager_phone_app_signs_in_lists_the_queue_and_approves(): void
    {
        config(['system.setup_type' => 'mobile_only']);
        User::factory()->create(['role' => 'manager', 'email' => 'm@nexis.test', 'password' => 'secret-pass']);
        User::factory()->create(['role' => 'kitchen', 'email' => 'k@nexis.test', 'password' => 'secret-pass']);
        $this->postJson('/api/v1/auth/staff/login', ['login' => 'm@nexis.test', 'password' => 'wrong'])->assertStatus(422);
        $this->postJson('/api/v1/auth/staff/login', ['login' => $this->customer->phone, 'password' => 'password'])->assertStatus(422);
        $this->postJson('/api/v1/auth/staff/login', ['login' => 'k@nexis.test', 'password' => 'secret-pass'])->assertOk();
        $this->assertSame([], User::where('role', 'kitchen')->first()->tokens()->first()->abilities);

        $token = $this->postJson('/api/v1/auth/staff/login', ['login' => 'm@nexis.test', 'password' => 'secret-pass'])
            ->assertOk()->assertJsonPath('user.role', 'manager')->json('token');

        $order = $this->order();
        $paymentId = $this->checkout($order, '01899999999');
        $this->asCustomer()->postJson("/api/v1/payments/{$paymentId}/trxid", ['phone' => '01899999999', 'trx_id' => 'BKX12345AB', 'sender_last4' => '9999'])->assertOk();
        $this->app['auth']->forgetGuards();

        $this->withToken($token)->getJson('/api/v1/manager/orders')->assertOk()
            ->assertJsonPath('orders.0.id', $order->id)->assertJsonPath('orders.0.status', 'pending_approval')
            ->assertJsonPath('orders.0.items.0.name', 'Biryani')->assertJsonPath('orders.0.payment.trx_id', 'BKX12345AB')
            ->assertJsonPath('orders.0.payment.sim_number', '01711111111');
        $this->withToken($token)->postJson("/api/v1/manager/orders/{$order->id}/approve-trxid", ['received_amount' => '250.00'])->assertOk();
        $this->assertSame('accepted', $order->refresh()->status);

        config(['system.setup_type' => 'hybrid']);
        $this->postJson('/api/v1/auth/staff/login', ['login' => 'm@nexis.test', 'password' => 'secret-pass'])->assertNotFound();
    }

    private function order(): Order
    {
        $order = Order::forceCreate(['virtual_brand_id' => $this->brandId, 'customer_id' => $this->customer->id, 'mode' => 'on_demand', 'payment_method' => 'bkash', 'total' => '250.00']);
        DB::table('order_items')->insert(['order_id' => $order->id, 'menu_item_id' => $this->itemId, 'qty' => 1, 'unit_price' => 250, 'line_total' => 250]);

        return $order;
    }

    private function asCustomer(?User $user = null): static
    {
        Sanctum::actingAs($user ?? $this->customer, ['*']);

        return $this;
    }

    private function checkout(Order $order, string $phone): int
    {
        return $this->asCustomer()->postJson('/api/v1/checkout/mfs', ['order_id' => $order->id, 'provider' => 'bkash', 'phone' => $phone])->json('payment_id');
    }

    private function sms(array $payload, string $secret = 'test-secret')
    {
        $body = json_encode($payload);
        $ts = time();

        return $this->call('POST', '/api/v1/payments/sms-reader/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_TIMESTAMP' => (string) $ts, 'HTTP_X_SIGNATURE' => hash_hmac('sha256', $ts.'.'.$body, $secret),
        ], $body);
    }
}
