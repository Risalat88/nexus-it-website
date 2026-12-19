<?php

namespace App\Http\Controllers;

use App\Jobs\SendSms;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

class AuthController extends Controller
{
    private const PHONE = ['required', 'regex:/^01[3-9]\d{8}$/'];

    private const TTL_SECONDS = 300;

    private const MAX_TRIES = 5;

    /** Staff tokens expire; customers and riders stay signed in on their own phones. */
    public const STAFF_TOKEN_DAYS = 30;

    /** Failed staff passwords per account per hour, from any address, before the account is paused. */
    private const ACCOUNT_MAX_FAILURES = 20;

    public function requestOtp(Request $request): JsonResponse
    {
        $phone = $request->validate(['phone' => self::PHONE])['phone'];
        if (RateLimiter::tooManyAttempts("otp-send:{$phone}", 3)) {
            return response()->json(['message' => 'Too many codes requested. Try again in a few minutes.'], 429);
        }
        RateLimiter::hit("otp-send:{$phone}", 600);

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        Cache::put("otp:{$phone}", ['hash' => Hash::make($code), 'tries' => 0, 'expires' => now()->addSeconds(self::TTL_SECONDS)->getTimestamp()], self::TTL_SECONDS);
        // After the response, not via the queue: an OTP cannot wait for the next cron minute.
        SendSms::dispatchAfterResponse($phone, "Your ".config('app.name')." code is {$code}. It expires in 5 minutes.");

        return response()->json(['expires_in' => self::TTL_SECONDS], 202);
    }

    public function verifyOtp(Request $request): JsonResponse
    {
        $data = $request->validate(['phone' => self::PHONE, 'code' => ['required', 'digits:6']]);
        $key = "otp:{$data['phone']}";
        $otp = Cache::get($key);
        if (! $otp || $otp['tries'] >= self::MAX_TRIES) {
            Cache::forget($key);

            return response()->json(['message' => 'Code expired. Request a new one.'], 422);
        }
        if (! Hash::check($data['code'], $otp['hash'])) {
            Cache::put($key, ['tries' => $otp['tries'] + 1] + $otp, max(1, $otp['expires'] - time()));

            return response()->json(['message' => 'Wrong code.'], 422);
        }
        Cache::forget($key);

        $user = User::where('phone', $data['phone'])->first()
            ?? User::forceCreate(['name' => 'Customer', 'phone' => $data['phone'], 'role' => 'customer']);
        // Phone OTP is for customers and riders only; counter and management roles need stronger sign-in.
        if (! in_array($user->role, ['customer', 'rider'], true)) {
            return response()->json(['message' => 'This account cannot sign in with an SMS code.'], 403);
        }
        $user->forceFill(['phone_verified_at' => now()])->save();

        return response()->json([
            'token' => $user->createToken('storefront', [$user->role])->plainTextToken,
            'user' => ['id' => $user->id, 'name' => $user->name, 'phone' => $user->phone, 'role' => $user->role],
        ]);
    }

    /** Manager / Kitchen phone apps (mobile-only setups; hybrid setups use the Client PC's desk/login). */
    public function staffLogin(Request $request): JsonResponse
    {
        abort_if(config('system.setup_type') === 'hybrid', 404);
        $user = self::staff($request, ['kitchen', 'manager', 'owner']);
        if ($user instanceof JsonResponse) {
            return $user;
        }
        $abilities = in_array($user->role, ['manager', 'owner'], true) ? ['trxid:approve'] : [];

        return response()->json([
            'token' => $user->createToken('staff-app:'.($request->input('device') ?? 'phone'), $abilities, now()->addDays(self::STAFF_TOKEN_DAYS))->plainTextToken,
            'user' => ['id' => $user->id, 'name' => $user->name, 'phone' => $user->phone, 'role' => $user->role],
        ]);
    }

    /** Signs this device out: its token stops working at once, whatever app it came from. */
    public function logout(Request $request): JsonResponse
    {
        $token = $request->user()->currentAccessToken();
        if ($token instanceof PersonalAccessToken) {
            $token->delete();
        }

        return response()->json(status: 204);
    }

    /** Password check shared by staff sign-ins; returns the user, or the error response to send. */
    public static function staff(Request $request, array $roles): User|JsonResponse
    {
        $data = $request->validate(['login' => ['required', 'string', 'max:255'], 'password' => ['required', 'string', 'max:255'], 'device' => ['nullable', 'string', 'max:64']]);
        $key = 'desk-login:'.Str::lower($data['login']).'|'.$request->ip();
        $account = 'staff-account:'.Str::lower($data['login']);
        if (RateLimiter::tooManyAttempts($key, 5) || RateLimiter::tooManyAttempts($account, self::ACCOUNT_MAX_FAILURES)) {
            return response()->json(['message' => 'Too many attempts. Try again in a few minutes.'], 429);
        }

        $user = User::where('email', $data['login'])->orWhere('phone', $data['login'])->first();
        if (! $user || ! $user->password || ! Hash::check($data['password'], $user->password) || ! in_array($user->role, $roles, true)) {
            RateLimiter::hit($key, 300);
            RateLimiter::hit($account, 3600);

            return response()->json(['message' => 'Wrong login or password.'], 422);
        }
        RateLimiter::clear($key);

        return $user;
    }
}
