<?php

namespace Tests\Feature;

use Tests\TestCase;

class MfsModeTest extends TestCase
{
    public function test_trxid_mode_hides_official_callbacks(): void
    {
        config(['payments.mfs_mode' => 'trxid']);

        $this->postJson('/api/v1/payments/bkash/callback')->assertNotFound();
        $this->postJson('/api/v1/payments/nagad/callback')->assertNotFound();
        $this->postJson('/api/v1/payments/1/trxid/approve')->assertStatus(501);
    }

    public function test_official_api_mode_hides_trxid_approval(): void
    {
        config(['payments.mfs_mode' => 'official_api']);

        $this->postJson('/api/v1/payments/1/trxid/approve')->assertNotFound();
        $this->postJson('/api/v1/payments/bkash/callback')->assertStatus(501);
    }

    public function test_manifest_exposes_only_mode_and_flags(): void
    {
        config([
            'payments.mfs_mode' => 'official_api',
            'payments.bkash.app_secret' => 'should-not-leak',
            'system.setup_type' => 'hybrid',
            'system.active_verticals' => ['restaurant'],
        ]);

        $response = $this->getJson('/api/v1/system/manifest')
            ->assertOk()
            ->assertExactJson([
                'setup_type' => 'hybrid',
                'verticals' => ['restaurant' => true, 'isp' => false],
                'mfs_mode' => 'official_api',
            ]);

        $this->assertStringNotContainsString('should-not-leak', $response->getContent());
    }
}
