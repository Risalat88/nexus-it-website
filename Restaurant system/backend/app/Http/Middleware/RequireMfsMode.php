<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireMfsMode
{
    public function handle(Request $request, Closure $next, string $mode): Response
    {
        abort_unless(config('payments.mfs_mode') === $mode, 404);

        return $next($request);
    }
}
