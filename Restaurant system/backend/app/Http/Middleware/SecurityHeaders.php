<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $response->headers->add([
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            // The storefront asks for the phone's location to place the drop pin; nothing else.
            'Permissions-Policy' => 'geolocation=(self), camera=(), microphone=(), payment=()',
        ]);

        return $response;
    }
}
