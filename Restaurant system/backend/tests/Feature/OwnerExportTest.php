<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OwnerExportTest extends TestCase
{
    use RefreshDatabase;

    public function test_exports_stay_open_when_licence_is_read_only_locked(): void
    {
        DB::table('tenant_licenses')->update(['status' => 'read_only_locked']);
        User::factory()->create(['role' => 'customer', 'name' => '=HYPERLINK("x")', 'phone' => '01700000000']);
        Sanctum::actingAs(User::factory()->create(['role' => 'owner']));

        $csv = $this->get('/api/v1/owner/export/customers?format=csv')->assertOk()->streamedContent();
        $this->assertStringStartsWith('id,name,phone', $csv);
        $this->assertStringContainsString("'=HYPERLINK", $csv);

        foreach (['orders', 'menu_bom', 'ledger'] as $dataset) {
            $this->get("/api/v1/owner/export/{$dataset}")->assertOk();
        }
        $pdf = $this->get('/api/v1/owner/export/ledger?format=pdf')->assertOk()->streamedContent();
        $this->assertStringStartsWith('%PDF-1.4', $pdf);
        $this->assertStringEndsWith('%%EOF', $pdf);
    }

    public function test_only_owner_or_manager_can_export(): void
    {
        $this->getJson('/api/v1/owner/export/ledger')->assertUnauthorized();
        Sanctum::actingAs(User::factory()->create(['role' => 'customer']));
        $this->getJson('/api/v1/owner/export/ledger')->assertForbidden();
        Sanctum::actingAs(User::factory()->create(['role' => 'manager']));
        $this->getJson('/api/v1/owner/export/payroll')->assertNotFound();
        $this->getJson('/api/v1/owner/export/ledger?format=xlsx')->assertUnprocessable();
    }
}
