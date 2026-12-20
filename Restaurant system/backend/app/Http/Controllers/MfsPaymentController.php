<?php

namespace App\Http\Controllers;

use App\Contracts\MfsGateway;
use App\Models\Order;
use App\Models\Payment;
use App\Services\Payments\OfficialApiGateway;
use App\Services\Payments\TrxIdGateway;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MfsPaymentController extends Controller
{
    public function checkout(Request $request, MfsGateway $gateway): JsonResponse
    {
        $data = $request->validate([
            'order_id' => ['required', 'integer', 'exists:orders,id'],
            'provider' => ['required', 'in:bkash,nagad'],
            'phone' => ['required', 'regex:/^01[3-9]\d{8}$/'],
        ]);

        $order = Order::findOrFail($data['order_id']);
        abort_unless((int) $order->customer_id === $request->user()->id, 404); // only the customer's own order

        return response()->json($gateway->checkout($order, $data['provider'], $data['phone']), 201);
    }

    public function submitTrxId(Request $request, Payment $payment, TrxIdGateway $gateway): JsonResponse
    {
        $data = $request->validate([
            'phone' => ['required', 'regex:/^01[3-9]\d{8}$/'],
            'trx_id' => ['required', 'string', 'alpha_num', 'between:8,20'],
            'sender_last4' => ['required', 'digits:4'],
        ]);

        abort_unless((int) Order::whereKey($payment->order_id)->value('customer_id') === $request->user()->id, 404);
        $payment = $gateway->submitTrxId($payment, $data['phone'], $data['trx_id'], $data['sender_last4']);

        return response()->json(['payment_id' => $payment->id, 'status' => $payment->status]);
    }

    public function smsReaderWebhook(Request $request, TrxIdGateway $gateway): JsonResponse
    {
        return response()->json($gateway->handleWebhook($request));
    }

    public function officialCallback(Request $request, OfficialApiGateway $gateway): JsonResponse
    {
        return response()->json($gateway->handleWebhook($request));
    }
}
