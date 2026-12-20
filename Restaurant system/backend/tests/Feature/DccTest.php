<?php

namespace Tests\Feature;

use App\Http\Middleware\VerifyDccSignature;
use App\Models\Order;
use App\Models\RiderProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class DccTest extends TestCase
{
    use RefreshDatabase;

    private array $key = [];

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        config(['system.setup_type' => 'hybrid', 'payments.mfs_mode' => 'trxid']);
    }

    private function issue(string $client = 'Dev laptop', array $opts = []): array
    {
        Artisan::call('dcc:rotate-key', ['client' => $client] + $opts);
        preg_match('/(dcc_[a-z0-9]{16})\.([a-f0-9]{64})/', Artisan::output(), $m);

        return $m ? ['id' => $m[1], 'secret' => $m[2]] : [];
    }

    private function signed(string $method, string $uri, ?string $body = null, array $override = [], ?array $key = null)
    {
        $key ??= $this->key;
        $path = ltrim(parse_url($uri, PHP_URL_PATH), '/');
        $h = $override + ['X-DCC-Key-Id' => $key['id'], 'X-DCC-Timestamp' => (string) time(), 'X-DCC-Nonce' => Str::random(24)];
        $h['X-DCC-Signature'] ??= hash_hmac('sha256', implode("\n", [$method, $path, $h['X-DCC-Timestamp'], $h['X-DCC-Nonce'], hash('sha256', $body ?? '')]), $key['secret']);

        return $this->call($method, $uri, [], [], [], $this->transformHeadersToServerVars($h + ['Accept' => 'application/json', 'Content-Type' => 'application/json']), $body);
    }

    public function test_rotate_and_revoke_are_per_client_and_audited(): void
    {
        $this->getJson('/api/dcc/v1/health')->assertUnauthorized();
        $old = $this->issue();
        $other = $this->issue('Second PC');
        $this->signed('GET', '/api/dcc/v1/health', key: $old)->assertOk();
        $this->assertNull(DB::table('dcc_keys')->where('secret', 'like', "%{$old['secret']}%")->first(), 'secret stored in clear');

        $new = $this->issue();
        $this->signed('GET', '/api/dcc/v1/health', key: $old)->assertUnauthorized();
        $this->signed('GET', '/api/dcc/v1/health', key: $new)->assertOk();
        $this->signed('GET', '/api/dcc/v1/health', key: $other)->assertOk();

        $this->assertSame([], $this->issue('Dev laptop', ['--revoke' => true]));
        $this->signed('GET', '/api/dcc/v1/health', key: $new)->assertUnauthorized();
        $this->signed('GET', '/api/dcc/v1/health', key: $other)->assertOk();

        $outcomes = DB::table('dcc_audit_logs')->pluck('outcome')->all();
        $this->assertContains('revoked key', $outcomes);
        $this->assertContains('timestamp outside ±5 min', $outcomes);
        $this->assertTrue(VerifyDccSignature::verifyChain());
        DB::table('dcc_audit_logs')->where('outcome', 'revoked key')->limit(1)->update(['outcome' => 'ok']);
        $this->assertFalse(VerifyDccSignature::verifyChain(), 'edited audit row must break the chain');
    }

    public function test_skew_tampering_replay_and_user_tokens_are_refused(): void
    {
        $this->key = $this->issue();
        $this->signed('GET', '/api/dcc/v1/health', null, ['X-DCC-Timestamp' => (string) (time() - 280)])->assertOk();
        $this->signed('GET', '/api/dcc/v1/health', null, ['X-DCC-Timestamp' => (string) (time() + 310)])->assertUnauthorized();
        $this->signed('GET', '/api/dcc/v1/health', null, ['X-DCC-Signature' => str_repeat('0', 64)])->assertUnauthorized();
        $this->signed('GET', '/api/dcc/v1/health', null, ['X-DCC-Nonce' => 'same-nonce-123456789'])->assertOk();
        $this->signed('GET', '/api/dcc/v1/health', null, ['X-DCC-Nonce' => 'same-nonce-123456789'])->assertUnauthorized();

        // The body is signed: a signature over one order id cannot be reused for another.
        $ts = (string) time();
        $sig = hash_hmac('sha256', implode("\n", ['POST', 'api/dcc/v1/repair/redispatch_order', $ts, 'nonce-aaaaaaaaaaaaaaaa', hash('sha256', '{"order_id":1}')]), $this->key['secret']);
        $this->signed('POST', '/api/dcc/v1/repair/redispatch_order', '{"order_id":2}', ['X-DCC-Timestamp' => $ts, 'X-DCC-Nonce' => 'nonce-aaaaaaaaaaaaaaaa', 'X-DCC-Signature' => $sig])->assertUnauthorized();

        $token = User::factory()->create(['role' => 'owner'])->createToken('x')->plainTextToken;
        $this->signed('GET', '/api/dcc/v1/health', null, ['Authorization' => "Bearer {$token}"])->assertStatus(400);
        $this->assertSame(['400', '401', '401', '200', '401', '401', '200'], DB::table('dcc_audit_logs')->where('method', '!=', 'CLI')->orderByDesc('id')->limit(7)->pluck('status')->map(fn ($s) => (string) $s)->all());
    }

    public function test_health_reports_operations_without_secrets(): void
    {
        $this->key = $this->issue();
        config(['payments.sms_reader.secret' => 'sms-reader-secret-value']);
        DB::table('system_status')->insert([
            ['key' => 'cron_heartbeat_at', 'value' => now()->subMinutes(2)->toIso8601String(), 'updated_at' => now()],
            ['key' => 'last_verified_backup_at', 'value' => now()->subHours(3)->toIso8601String(), 'updated_at' => now()],
            ['key' => 'last_verified_backup_sha256', 'value' => str_repeat('a', 64), 'updated_at' => now()],
        ]);
        DB::table('stock_alarms')->insert(['tier' => 'red', 'status' => 'open', 'triggered_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $brand = DB::table('virtual_brands')->insertGetId(['name' => 'B', 'slug' => 'b']);
        $rider = RiderProfile::forceCreate(['user_id' => User::factory()->create(['role' => 'rider'])->id, 'kyc_status' => 'verified', 'is_online' => false]);
        $stuck = Order::forceCreate(['virtual_brand_id' => $brand, 'mode' => 'on_demand', 'status' => 'preparing', 'rider_profile_id' => $rider->id]);

        $manager = User::factory()->create(['role' => 'manager']);
        $this->withHeaders(['Authorization' => 'Bearer '.$manager->createToken('m')->plainTextToken, 'X-App-Version' => 'manager/0.0.9', 'X-Printer-Status' => 'paper_out'])
            ->getJson('/api/v1/manager/capacity');
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        $res = $this->signed('GET', '/api/dcc/v1/health')->assertOk()
            ->assertJsonPath('mfs_mode', 'trxid')->assertJsonPath('trxid_queue', 0)
            ->assertJsonPath('backup.sha256', str_repeat('a', 64))->assertJsonPath('backup.age_h', 3)
            ->assertJsonPath('alarms.0.tier', 'red')->assertJsonPath('stuck_orders.0.id', $stuck->id)
            ->assertJsonPath('bt_printers.0.app', 'manager')->assertJsonPath('bt_printers.0.status', 'paper_out')
            ->assertJsonPath('apps.seen.0.version', '0.0.9')
            ->assertJsonPath('ledger.chain_ok', true)->assertJsonPath('ledger.dcc_audit_ok', true);
        $this->assertGreaterThanOrEqual(120, $res->json('cron.lag_s'));
        foreach ([config('app.key'), 'sms-reader-secret-value'] as $secret) {
            $this->assertStringNotContainsString((string) $secret, $res->getContent());
        }
    }

    public function test_health_reports_hosting_licence_and_real_offsite_backup(): void
    {
        $this->key = $this->issue();
        DB::table('backup_runs')->insert([
            ['status' => 'verified', 'storage' => 's3', 'sha256' => str_repeat('b', 64), 'started_at' => now()->subHours(5), 'verified_at' => now()->subHours(5)],
            ['status' => 'verified', 'storage' => 'local', 'sha256' => str_repeat('c', 64), 'started_at' => now()->subHour(), 'verified_at' => now()->subHour()],
        ]);
        $this->signed('GET', '/api/dcc/v1/health')->assertOk()
            ->assertJsonPath('hosting_type', 'whm_reseller')->assertJsonPath('redis_status', 'not_used')->assertJsonPath('gps_store', 'mariadb')
            ->assertJsonPath('mariadb_version', null)->assertJsonPath('disk_used_pct', fn ($v) => $v === null || is_int($v))
            ->assertJsonPath('backup.offsite.sha256', str_repeat('b', 64))->assertJsonPath('backup.offsite.age_h', 5)
            ->assertJsonPath('license.status', 'active')->assertJsonPath('license.billing_cycle', 'monthly')->assertJsonPath('license.grace_ends_at', null)
            ->assertJsonMissingPath('mfs_secret')->assertJsonStructure(['ram_swap_pct', 'php_fpm_hint', 'cron', 'queue', 'trxid_queue', 'sims', 'ledger', 'bt_printers', 'desk', 'alarms', 'apps']);
    }

    public function test_license_changes_are_validated_audited_and_never_touch_money(): void
    {
        $this->key = $this->issue();
        $journal = DB::table('journal_entries')->count();
        $orders = DB::table('orders')->count();

        $this->signed('POST', '/api/dcc/v1/license', json_encode(['plan_tier' => 'pro_hybrid', 'billing_cycle' => 'annual', 'extend_months' => 12]))->assertOk()
            ->assertJsonPath('plan_tier', 'pro_hybrid')->assertJsonPath('billing_cycle', 'annual')->assertJsonPath('paid_until', today()->addYear()->toDateString());
        $this->signed('POST', '/api/dcc/v1/license', json_encode(['status' => 'grace']))->assertJsonPath('status', 'grace')
            ->assertJsonPath('grace_ends_at', fn ($v) => str_starts_with($v, now()->addDays(7)->toDateString()));
        $this->signed('POST', '/api/dcc/v1/license', json_encode(['status' => 'read_only_locked', 'paid_until' => '2027-01-31']))
            ->assertJsonPath('status', 'read_only_locked')->assertJsonPath('grace_ends_at', null)->assertJsonPath('paid_until', '2027-01-31');
        $this->getJson('/api/v1/system/manifest')->assertJsonPath('license_status', 'read_only_locked');

        $this->travel(61)->seconds(); // past the per-key POST rate limit
        foreach ([['status' => 'paused'], ['extend_months' => 5], ['paid_until' => '2027-01-31', 'extend_months' => 1], ['grace_ends_at' => '2020-01-01'], []] as $bad) {
            $this->signed('POST', '/api/dcc/v1/license', json_encode($bad))->assertStatus(422);
        }

        $audit = DB::table('dcc_audit_logs')->where('path', 'license-change')->orderBy('id')->pluck('outcome');
        $this->assertCount(3, $audit);
        $this->assertStringContainsString('plan_tier: starter_mobile_only -> pro_hybrid', $audit[0]);
        $this->assertStringContainsString('status: grace -> read_only_locked', $audit[2]);
        $this->assertTrue(VerifyDccSignature::verifyChain());
        $this->assertSame([$journal, $orders], [DB::table('journal_entries')->count(), DB::table('orders')->count()]);
        $this->signed('POST', '/api/dcc/v1/repair/verify_offsite_backup')->assertStatus(500)->assertJsonPath('output', fn ($o) => str_contains($o, 'not configured'));
    }

    public function test_run_migrations_needs_a_recent_verified_backup(): void
    {
        $this->key = $this->issue();
        $this->signed('POST', '/api/dcc/v1/repair/run_migrations')->assertStatus(500)
            ->assertJsonPath('ok', false)->assertJsonPath('output', fn ($o) => str_contains($o, 'no verified backup'));

        DB::table('system_status')->insert(['key' => 'last_verified_backup_at', 'value' => now()->subDays(3)->toIso8601String(), 'updated_at' => now()]);
        $this->signed('POST', '/api/dcc/v1/repair/run_migrations')->assertJsonPath('ok', false);

        DB::table('system_status')->where('key', 'last_verified_backup_at')->update(['value' => now()->subHour()->toIso8601String()]);
        $this->signed('POST', '/api/dcc/v1/repair/run_migrations')->assertOk()->assertJsonPath('ok', true);
    }

    public function test_repairs_are_whitelisted_and_never_touch_money(): void
    {
        $this->key = $this->issue();
        $brand = DB::table('virtual_brands')->insertGetId(['name' => 'B', 'slug' => 'b']);
        $rider = RiderProfile::forceCreate(['user_id' => User::factory()->create(['role' => 'rider'])->id, 'kyc_status' => 'verified', 'is_online' => false]);
        $stuck = Order::forceCreate(['virtual_brand_id' => $brand, 'mode' => 'on_demand', 'status' => 'ready_for_pickup', 'rider_profile_id' => $rider->id]);
        $onRoad = Order::forceCreate(['virtual_brand_id' => $brand, 'mode' => 'on_demand', 'status' => 'out_for_delivery', 'rider_profile_id' => $rider->id]);
        DB::table('failed_jobs')->insert(['uuid' => (string) Str::uuid(), 'connection' => 'database', 'queue' => 'default', 'payload' => json_encode(['displayName' => 'X', 'job' => 'X']), 'exception' => 'x']);
        $journal = DB::table('journal_entries')->count();
        $payments = DB::table('payments')->count();

        $this->signed('POST', '/api/dcc/v1/repair/redispatch_order', json_encode(['order_id' => $stuck->id]))->assertOk();
        $this->assertNull($stuck->fresh()->rider_profile_id);
        $this->signed('POST', '/api/dcc/v1/repair/redispatch_order', json_encode(['order_id' => $onRoad->id]))->assertStatus(422);
        $this->assertSame($rider->id, $onRoad->fresh()->rider_profile_id);
        $this->signed('POST', '/api/dcc/v1/repair/release_expired_locks')->assertOk();
        $this->signed('POST', '/api/dcc/v1/repair/retry_failed_jobs')->assertOk();
        $this->assertSame(0, DB::table('failed_jobs')->count());
        $this->signed('POST', '/api/dcc/v1/repair/reset_frozen_timer')->assertOk();
        $this->signed('POST', '/api/dcc/v1/repair/run_hosting_check')->assertJsonPath('output', fn ($o) => str_contains($o, 'Cron heartbeat'));
        $this->travel(61)->seconds(); // past the per-key repair rate limit window
        foreach (['reverse_journal', 'approve_trxid', 'adjust_balance', 'refund_payment', 'clear_orphan_pings'] as $bad) {
            $this->signed('POST', "/api/dcc/v1/repair/{$bad}")->assertForbidden();
        }
        $this->assertSame($journal, DB::table('journal_entries')->count());
        $this->assertSame($payments, DB::table('payments')->count());
        $this->assertSame(11, DB::table('dcc_audit_logs')->where('path', 'like', 'api/dcc/v1/repair/%')->count());

        for ($i = 0; $i < 4; $i++) {
            $this->signed('POST', '/api/dcc/v1/repair/release_expired_locks')->assertOk();
        }
        $this->signed('POST', '/api/dcc/v1/repair/clear_cache')->assertOk()->assertJsonPath('output', fn ($o) => str_contains($o, 'Configuration cache cleared'));
        $this->signed('POST', '/api/dcc/v1/repair/release_expired_locks')->assertTooManyRequests();
    }

    public function test_dcc_keys_get_403_on_every_money_route_even_with_a_staff_token(): void
    {
        $this->key = $this->issue();
        $token = User::factory()->create(['role' => 'owner'])->createToken('desk', ['desk', 'trxid:approve'])->plainTextToken;
        $money = ['/api/v1/desk/journal/1/reverse', '/api/v1/desk/dine-in/settle', '/api/v1/manager/orders/1/approve-trxid',
            '/api/v1/payments/1/trxid', '/api/v1/checkout/mfs', '/api/v1/rider/rewards/redeem', '/api/v1/manager/pantry/restocks'];
        foreach ($money as $uri) {
            $this->signed('POST', $uri, '{}')->assertForbidden();
            $this->signed('POST', $uri, '{}', ['Authorization' => "Bearer {$token}"])->assertForbidden();
            $this->call('POST', $uri, [], [], [], $this->transformHeadersToServerVars(['Accept' => 'application/json', 'X-DCC-Signature' => 'x']))->assertForbidden();
        }
        // official_api stays a hidden 404 while trxid is active, signed or not.
        $this->signed('POST', '/api/v1/payments/bkash/callback', '{}')->assertNotFound();
        $this->assertSame(21, DB::table('dcc_audit_logs')->where('status', 403)->count());
    }
}
