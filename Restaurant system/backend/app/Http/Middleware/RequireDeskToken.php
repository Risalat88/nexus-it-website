<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/** Restaurant PC routes: hybrid setups only, and only a token issued by desk/login (ability `desk`), never a phone-app token. */
class RequireDeskToken
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(config('system.setup_type') === 'hybrid', 404);
        $token = $request->user()?->currentAccessToken();
        abort_unless($token instanceof PersonalAccessToken && $token->can('desk'), 403);

        return $next($request);
    }
}
