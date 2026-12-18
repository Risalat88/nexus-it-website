<?php

namespace App\Http\Controllers;

use App\Jobs\SendSms;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

class AuthController extends Controller
{
    private const PHONE = ['required', 'regex:/^01[3-9]\d{8}$/'];

    private const TTL_SECONDS = 300;

    private const MAX_TRIES = 5;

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
        if ($user->role !== 'customer') {
            return response()->json(['message' => 'Staff accounts sign in from the staff apps.'], 403);
        }
        $user->forceFill(['phone_verified_at' => now()])->save();

        return response()->json([
            'token' => $user->createToken('storefront')->plainTextToken,
            'user' => ['id' => $user->id, 'name' => $user->name, 'phone' => $user->phone],
        ]);
    }
}
