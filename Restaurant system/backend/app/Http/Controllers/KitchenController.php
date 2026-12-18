<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Services\OrderService;
use App\Services\SubscriptionService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class KitchenController extends Controller
{
    public function __construct(private OrderService $orders) {}

    public function status(Request $request, Order $order): JsonResponse
    {
        $to = $request->validate(['status' => ['required', 'in:preparing,ready_for_pickup,delivered']])['status'];
        if ($to === 'delivered' && $order->delivery_zone_id !== null) {
            throw new DomainException('Delivery orders are completed by the rider.');
        }

        return response()->json(['order_id' => $order->id, 'status' => $this->orders->transition($order, $to)->status]);
    }

    public function handover(Request $request, Order $order): JsonResponse
    {
        $pin = $request->validate(['pin' => ['required', 'digits:4']])['pin'];
        $order = $this->orders->handover($order, $pin);

        return response()->json(['order_id' => $order->id, 'status' => $order->status, 'picked_up_at' => $order->picked_up_at]);
    }

    public function prepSheet(Request $request, SubscriptionService $subscriptions): JsonResponse
    {
        $date = $request->validate(['date' => ['nullable', 'date_format:Y-m-d']])['date'] ?? today()->toDateString();

        return response()->json($subscriptions->prepSheet($date));
    }
}
