<?php

namespace Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class CloudflareProxyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Route::get('/_probe', fn (Request $r) => ['ip' => $r->ip(), 'secure' => $r->secure()]);
    }

    public function test_cloudflare_forwarded_client_ip_and_https_are_trusted(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '162.158.1.10'])
            ->withHeaders(['X-Forwarded-For' => '103.4.145.9', 'X-Forwarded-Proto' => 'https'])
            ->get('/_probe')->assertExactJson(['ip' => '103.4.145.9', 'secure' => true]);
    }

    public function test_tunnel_on_this_machine_is_trusted(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
            ->withHeaders(['X-Forwarded-For' => '103.4.145.9'])
            ->get('/_probe')->assertJsonPath('ip', '103.4.145.9');
    }

    public function test_forwarded_headers_from_anyone_else_are_ignored(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
            ->withHeaders(['X-Forwarded-For' => '1.2.3.4', 'X-Forwarded-Proto' => 'https'])
            ->get('/_probe')->assertExactJson(['ip' => '203.0.113.7', 'secure' => false]);
    }
}
