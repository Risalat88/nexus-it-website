<?php

namespace App\Http\Middleware;

use App\Models\TenantLicense;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** read_only_locked pauses new online orders; in-flight orders, deliveries, history and exports keep working. */
class CheckTenantLicense
{
    public function handle(Request $request, Closure $next): Response
    {
        if (TenantLicense::current()->status === 'read_only_locked') {
            return response()->json(['error' => 'ordering_paused'], 402);
        }

        return $next($request);
    }
}
