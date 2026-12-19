<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Developer Diagnostics PC requests, signed per client:
 *   X-DCC-Key-Id, X-DCC-Timestamp (±5 min), X-DCC-Nonce (single use),
 *   X-DCC-Signature = HMAC-SHA256(secret, "METHOD\npath\ntimestamp\nnonce\nsha256(body)"), path like api/dcc/v1/health.
 * No user session or token is accepted here. Every attempt, passed or refused, lands in the hash-chained dcc_audit_logs.
 */
class VerifyDccSignature
{
    public const MAX_SKEW = 300;

    public function handle(Request $request, Closure $next): Response
    {
        $keyId = Str::limit((string) $request->header('X-DCC-Key-Id'), 64, '');
        $bodyHash = hash('sha256', $request->getContent());
        $refuse = function (int $status, string $why) use ($request, $keyId, $bodyHash) {
            self::audit($keyId ?: null, $request->method(), $request->path(), $status, $why, $bodyHash, $request->ip());

            return response()->json(['message' => $status === 400 ? $why : 'Bad signature.'], $status);
        };

        if ($request->bearerToken() || $request->hasCookie(config('session.cookie'))) {
            return $refuse(400, 'DCC routes take no user token or session.');
        }
        $ts = (string) $request->header('X-DCC-Timestamp');
        $nonce = (string) $request->header('X-DCC-Nonce');
        if (! ctype_digit($ts) || abs(time() - (int) $ts) > self::MAX_SKEW) {
            return $refuse(401, 'timestamp outside ±5 min');
        }
        if (preg_match('/^[A-Za-z0-9_-]{16,64}$/', $nonce) !== 1) {
            return $refuse(401, 'bad nonce');
        }
        $key = DB::table('dcc_keys')->where('key_id', $keyId)->first();
        if (! $key || $key->revoked_at) {
            return $refuse(401, $key ? 'revoked key' : 'unknown key');
        }
        try {
            $secret = Crypt::decryptString($key->secret);
        } catch (DecryptException) {
            return $refuse(401, 'key unreadable (APP_KEY changed): rotate it');
        }
        $expected = hash_hmac('sha256', implode("\n", [$request->method(), $request->path(), $ts, $nonce, $bodyHash]), $secret);
        if (! hash_equals($expected, (string) $request->header('X-DCC-Signature'))) {
            return $refuse(401, 'signature mismatch');
        }
        if (! Cache::add("dcc-nonce:{$keyId}:{$nonce}", 1, self::MAX_SKEW * 2)) {
            return $refuse(401, 'replayed nonce');
        }

        DB::table('dcc_keys')->where('id', $key->id)->update(['last_used_at' => now()]);
        $response = $next($request);
        $outcome = $response->getStatusCode() < 400 ? 'ok' : (json_decode((string) $response->getContent(), true)['message'] ?? 'error');
        self::audit($keyId, $request->method(), $request->path(), $response->getStatusCode(), $outcome, $bodyHash, $request->ip());

        return $response;
    }

    /** Appends one hash-chained audit row; the lock keeps the chain linear under concurrent requests. */
    public static function audit(?string $keyId, string $method, string $path, int $status, string $outcome, string $bodyHash, ?string $ip = null): void
    {
        DB::transaction(function () use ($keyId, $method, $path, $status, $outcome, $bodyHash, $ip) {
            $prev = DB::table('dcc_audit_logs')->orderByDesc('id')->lockForUpdate()->value('hash') ?? str_repeat('0', 64);
            $row = ['key_id' => $keyId, 'ip' => $ip, 'method' => $method, 'path' => Str::limit($path, 255, ''), 'status' => $status,
                'outcome' => Str::limit($outcome, 255, ''), 'body_sha256' => $bodyHash ?: hash('sha256', ''), 'prev_hash' => $prev, 'created_at' => now()->toDateTimeString()];
            DB::table('dcc_audit_logs')->insert($row + ['hash' => self::hashRow($row)]);
        });
    }

    public static function hashRow(array $row): string
    {
        return hash('sha256', implode('|', array_map(fn ($k) => (string) $row[$k], ['prev_hash', 'key_id', 'ip', 'method', 'path', 'status', 'outcome', 'body_sha256', 'created_at'])));
    }

    public static function verifyChain(): bool
    {
        $prev = str_repeat('0', 64);
        foreach (DB::table('dcc_audit_logs')->orderBy('id')->lazy() as $r) {
            $row = (array) $r;
            $row['created_at'] = Carbon::parse($row['created_at'])->toDateTimeString();
            if ($row['prev_hash'] !== $prev || ! hash_equals($row['hash'], self::hashRow($row))) {
                return false;
            }
            $prev = $row['hash'];
        }

        return true;
    }
}
