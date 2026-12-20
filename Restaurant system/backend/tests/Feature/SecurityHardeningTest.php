<?php

namespace Tests\Feature;

use App\Jobs\SendSms;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\InventoryQuotaService;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->manager = User::factory()->create(['role' => 'manager', 'email' => 'm@nexis.test', 'password' => 'secret-pass']);
    }

    public function test_desk_routes_take_phone_staff_tokens_only_in_mobile_only(): void
    {
        // Mobile-only has no Restaurant PC: the Manager/Kitchen apps' staff tokens run these routes, with roles still enforced.
        config(['system.setup_type' => 'mobile_only']);
        $token = $this->postJson('/api/v1/auth/staff/login', ['login' => 'm@nexis.test', 'password' => 'secret-pass'])->assertOk()->json('token');
        foreach (['/api/v1/desk/journal', '/api/v1/desk/sync'] as $url) {
            $this->withToken($token)->getJson($url)->assertOk();
        }
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs(User::factory()->create(['role' => 'customer']), ['customer']);
        $this->getJson('/api/v1/desk/sync')->assertForbidden();

        // In hybrid, a token without the desk ability (phone app, customer) is refused even for a manager.
        config(['system.setup_type' => 'hybrid']);
        Sanctum::actingAs($this->manager, ['trxid:approve']);
        $this->getJson('/api/v1/desk/journal')->assertForbidden();
        Sanctum::actingAs($this->manager, ['desk']);
        $this->getJson('/api/v1/desk/journal')->assertOk();
    }

    public function test_tokens_carry_narrow_abilities_and_staff_tokens_expire(): void
    {
        $this->postJson('/api/v1/auth/otp', ['phone' => '01711111111'])->assertStatus(202);
        Cache()->put('otp:01711111111', ['hash' => Hash::make('123456'), 'tries' => 0, 'expires' => now()->addMinutes(5)->getTimestamp()], 300);
        $customer = $this->postJson('/api/v1/auth/otp/verify', ['phone' => '01711111111', 'code' => '123456'])->assertOk()->json('token');
        $this->assertSame(['customer'], PersonalAccessToken::findToken($customer)->abilities);
        $this->assertNull(PersonalAccessToken::findToken($customer)->expires_at);

        config(['system.setup_type' => 'mobile_only']);
        $staff = PersonalAccessToken::findToken($this->postJson('/api/v1/auth/staff/login', ['login' => 'm@nexis.test', 'password' => 'secret-pass'])->json('token'));
        $this->assertTrue($staff->expires_at->between(now()->addDays(29), now()->addDays(31)));

        config(['system.setup_type' => 'hybrid']);
        $plain = $this->postJson('/api/v1/desk/login', ['login' => 'm@nexis.test', 'password' => 'secret-pass'])->json('token');
        $this->assertTrue(PersonalAccessToken::findToken($plain)->expires_at->between(now()->addDays(29), now()->addDays(31)));
        $this->withToken($plain)->getJson('/api/v1/desk/journal')->assertOk();
        $this->travel(31)->days();
        $this->app['auth']->forgetGuards();
        $this->withToken($plain)->getJson('/api/v1/desk/journal')->assertUnauthorized();
    }

    public function test_logout_revokes_the_token_at_once(): void
    {
        config(['system.setup_type' => 'mobile_only']);
        $token = $this->postJson('/api/v1/auth/staff/login', ['login' => 'm@nexis.test', 'password' => 'secret-pass'])->json('token');
        $this->withToken($token)->getJson('/api/v1/manager/orders')->assertOk();
        $this->withToken($token)->postJson('/api/v1/auth/logout')->assertNoContent();
        $this->assertSame(0, $this->manager->tokens()->count());
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/manager/orders')->assertUnauthorized();
        $this->postJson('/api/v1/auth/logout')->assertUnauthorized();
    }

    public function test_staff_account_locks_after_failures_from_many_addresses(): void
    {
        config(['system.setup_type' => 'mobile_only']);
        foreach (range(1, 20) as $i) {
            $this->withServerVariables(['REMOTE_ADDR' => "203.0.113.{$i}"])
                ->postJson('/api/v1/auth/staff/login', ['login' => 'm@nexis.test', 'password' => 'wrong'])->assertStatus(422);
        }
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.9'])
            ->postJson('/api/v1/auth/staff/login', ['login' => 'm@nexis.test', 'password' => 'secret-pass'])->assertStatus(429);
    }

    public function test_void_pin_guessing_locks_voids(): void
    {
        config(['system.setup_type' => 'hybrid']);
        $brandId = DB::table('virtual_brands')->insertGetId(['name' => 'B', 'slug' => 'b']);
        $itemId = DB::table('menu_items')->insertGetId(['virtual_brand_id' => $brandId, 'name' => 'Biryani', 'price' => 200]);
        app(InventoryQuotaService::class)->publishQuotas(today()->toDateString(), [$itemId => 10]);
        User::factory()->create(['role' => 'manager', 'manager_pin_hash' => Hash::make('2468')]);
        Sanctum::actingAs(User::factory()->create(['role' => 'cashier']), ['desk']);
        $ref = (string) Str::uuid();
        $this->postJson('/api/v1/desk/dine-in', ['client_ref' => $ref, 'table' => '2', 'items' => [['menu_item_id' => $itemId, 'qty' => 1]]]);
        $this->postJson('/api/v1/desk/dine-in/settle', ['client_refs' => [$ref]])->assertOk();
        $url = '/api/v1/desk/journal/'.JournalEntry::where('event', 'order_paid')->value('id').'/reverse';

        Sanctum::actingAs($this->manager, ['desk']);
        foreach (['1111', '1112', '1113', '1114', '1115'] as $pin) {
            $this->travel(13)->seconds(); // stay under the route's 5/min throttle: this checks the PIN lockout itself
            $this->postJson($url, ['pin' => $pin, 'reason' => 'x'])->assertStatus(422);
        }
        $this->travel(61)->seconds();
        $this->postJson($url, ['pin' => '2468', 'reason' => 'x'])->assertStatus(429);
        $this->travel(15)->minutes();
        $this->postJson($url, ['pin' => '2468', 'reason' => 'x'])->assertCreated();
    }

    public function test_rider_delivery_code_cannot_be_guessed_quickly(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'rider']), ['rider']);
        foreach (range(1, 10) as $i) {
            $this->postJson('/api/v1/rider/orders/999/deliver', ['lat' => 23.8, 'lng' => 90.4, 'otp' => '0000'])->assertStatus(404);
        }
        $this->postJson('/api/v1/rider/orders/999/deliver', ['lat' => 23.8, 'lng' => 90.4, 'otp' => '0000'])->assertStatus(429);
    }

    public function test_sign_in_codes_are_redacted_from_logs_off_the_test_pc(): void
    {
        $logged = [];
        Log::listen(function ($m) use (&$logged) {
            $logged[] = $m->context;
        });
        $this->app['env'] = 'production';
        (new SendSms('01711111111', 'Your Nexis code is 482913. It expires in 5 minutes.'))->handle();
        $this->assertSame(['phone' => '017*****111', 'message' => 'Your Nexis code is [redacted]. It expires in 5 minutes.'], $logged[0]);

        $this->app['env'] = 'local';
        (new SendSms('01711111111', 'Your Nexis code is 482913.'))->handle();
        $this->assertSame('Your Nexis code is 482913.', $logged[1]['message']);
    }

    public function test_demo_seeder_refuses_outside_test_machines(): void
    {
        $this->app['env'] = 'production';
        $this->expectException(\RuntimeException::class);
        (new DemoSeeder)->run();
    }

    public function test_security_headers_on_pages_and_api(): void
    {
        foreach (['/', '/api/v1/system/manifest'] as $url) {
            $this->get($url)->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('X-Frame-Options', 'DENY')
                ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        }
    }
}
