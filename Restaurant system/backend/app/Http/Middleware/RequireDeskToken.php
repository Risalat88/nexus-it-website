<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Restaurant-ops routes. Hybrid: only the Restaurant PC's token (desk/login, ability `desk`).
 * Mobile-only: there is no PC, so the Manager/Kitchen phone apps' staff tokens use them instead. Route roles still apply.
 */
class RequireDeskToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->user()?->currentAccessToken();
        $allowed = $token instanceof PersonalAccessToken && (config('system.setup_type') === 'hybrid'
            ? $token->can('desk')
            : str_starts_with($token->name, 'staff-app:'));
        abort_unless($allowed, 403);

        return $next($request);
    }
}
