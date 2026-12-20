<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LicenseTest extends TestCase
{
    use RefreshDatabase;

    public function test_read_only_lock_pauses_new_online_orders_only(): void
    {
        DB::table('tenant_licenses')->update(['status' => 'read_only_locked']);
        Sanctum::actingAs(User::factory()->create(['role' => 'customer']));

        $this->postJson('/api/v1/orders', [])->assertStatus(402)->assertExactJson(['error' => 'ordering_paused']);
        $this->postJson('/api/v1/subscriptions', [])->assertStatus(402)->assertExactJson(['error' => 'ordering_paused']);
        $this->postJson('/api/v1/checkout/mfs', [])->assertStatus(402)->assertExactJson(['error' => 'ordering_paused']);
        $this->getJson('/api/v1/orders')->assertOk();
        $this->getJson('/api/v1/system/manifest')->assertJsonPath('license_status', 'read_only_locked');
    }

    public function test_grace_still_takes_orders(): void
    {
        DB::table('tenant_licenses')->update(['status' => 'grace']);
        Sanctum::actingAs(User::factory()->create(['role' => 'customer']));

        $this->postJson('/api/v1/orders', [])->assertStatus(422);
    }
}
