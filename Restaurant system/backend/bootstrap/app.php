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
        $middleware->alias([
            'mfs.mode' => \App\Http\Middleware\RequireMfsMode::class,
            'role' => \App\Http\Middleware\RequireRole::class,
        ]);
        // A disabled MFS mode must 404 before auth can answer 401.
        $middleware->prependToPriorityList(
            before: \Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests::class,
            prepend: \App\Http\Middleware\RequireMfsMode::class,
        );
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // Business-rule violations (ledger, quotas) are client errors, not 500s.
        $exceptions->render(fn (\DomainException $e, $request) => $request->is('api/*')
            ? response()->json(['message' => $e->getMessage()], 422)
            : null);
    })->create();
