<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        // Behind Cloudflare (proxy or tunnel): take the client IP and https from its forwarded headers so rate limits key on the real phone.
        // shortcut: Cloudflare's published ranges (cloudflare.com/ips) as of 2026-12; refresh if they change.
        $middleware->trustProxies(at: [
            '127.0.0.1', '::1', // cloudflared on this machine
            '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18', '108.162.192.0/18',
            '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
            '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
            '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
        ]);
        $middleware->alias([
            'mfs.mode' => \App\Http\Middleware\RequireMfsMode::class,
            'role' => \App\Http\Middleware\RequireRole::class,
            'dcc.hmac' => \App\Http\Middleware\VerifyDccSignature::class,
            'desk.token' => \App\Http\Middleware\RequireDeskToken::class,
            'license.open' => \App\Http\Middleware\CheckTenantLicense::class,
        ]);
        $middleware->append(\App\Http\Middleware\SecurityHeaders::class);
        $middleware->appendToGroup('api', [\App\Http\Middleware\RejectDccCredentials::class, \App\Http\Middleware\RecordAppVersion::class]);
        // A disabled MFS mode must 404 before auth can answer 401.
        $middleware->prependToPriorityList(
            before: \Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests::class,
            prepend: \App\Http\Middleware\RequireMfsMode::class,
        );
        // A DCC-signed call to a staff route must get 403 before auth looks at any token it carries.
        $middleware->prependToPriorityList(
            before: \Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests::class,
            prepend: \App\Http\Middleware\RejectDccCredentials::class,
        );
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // Business-rule violations (ledger, quotas) are client errors, not 500s.
        $exceptions->render(fn (\DomainException $e, $request) => $request->is('api/*')
            ? response()->json(['message' => $e->getMessage()], 422)
            : null);
        $exceptions->dontReport(\DomainException::class); // expected refusals (wrong PIN, sold out) must not fill the host's log quota
    })->create();
