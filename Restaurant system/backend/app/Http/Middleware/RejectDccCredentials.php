<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * DCC keys are valid on api/dcc/v1/* only. Anywhere else (journals, payments, balances, TrxID approval included) a
 * DCC-signed request is refused with 403, even if it also carries a staff token.
 */
class RejectDccCredentials
{
    public function handle(Request $request, Closure $next): Response
    {
        $signed = $request->headers->has('X-DCC-Key-Id') || $request->headers->has('X-DCC-Signature');
        if ($signed && ! $request->is('api/dcc/v1/*')) {
            VerifyDccSignature::audit((string) $request->header('X-DCC-Key-Id') ?: null, $request->method(), $request->path(), 403, 'DCC key used outside diagnostics', hash('sha256', $request->getContent()), $request->ip());

            return response()->json(['message' => 'Diagnostics keys have no access to this route.'], 403);
        }

        return $next($request);
    }
}
