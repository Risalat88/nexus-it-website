<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;

// shortcut: handlers are stubs (501) until the payments/ledger tables exist; the mode gating is real.
class MfsPaymentController extends Controller
{
    public function officialCallback(string $provider): JsonResponse
    {
        return response()->json(['message' => 'Not implemented.'], 501);
    }

    public function approveTrxId(string $payment): JsonResponse
    {
        return response()->json(['message' => 'Not implemented.'], 501);
    }
}
