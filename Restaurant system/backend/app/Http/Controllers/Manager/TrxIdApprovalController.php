<?php

namespace App\Http\Controllers\Manager;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\Payments\TrxIdGateway;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

class TrxIdApprovalController extends Controller
{
    public function __invoke(Request $request, Order $order, TrxIdGateway $gateway): JsonResponse
    {
        // Only Manager App / Client PC tokens carry this ability; web sessions, public and DCC tokens do not.
        $token = $request->user()->currentAccessToken();
        abort_unless($token instanceof PersonalAccessToken && $token->can('trxid:approve'), 403);

        $data = $request->validate(['received_amount' => ['nullable', 'numeric', 'gt:0']]);
        $payment = $gateway->approve($order, $request->user(), $data['received_amount'] ?? null);

        return response()->json(['payment_id' => $payment->id, 'status' => $payment->status, 'order_status' => 'confirmed']);
    }
}
