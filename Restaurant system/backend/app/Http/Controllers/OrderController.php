<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Services\OrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OrderController extends Controller
{
    public function __construct(private OrderService $orders) {}

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:30'],
            'items.*.menu_item_id' => ['required', 'integer'],
            'items.*.qty' => ['required', 'integer', 'between:1,50'],
            'items.*.combo_option_ids' => ['nullable', 'array'],
            'items.*.combo_option_ids.*' => ['integer'],
            'payment_method' => ['required', 'in:cod,bkash,nagad'],
            'delivery_zone_id' => ['nullable', 'integer', 'exists:delivery_zones,id'],
            'drop_lat' => ['required_with:delivery_zone_id', 'nullable', 'numeric', 'between:-90,90'],
            'drop_lng' => ['required_with:delivery_zone_id', 'nullable', 'numeric', 'between:-180,180'],
            'subscription_calendar_id' => ['nullable', 'integer'],
        ]);

        $order = $this->orders->place($request->user(), $data);

        return response()->json([
            'order_id' => $order->id, 'status' => $order->status, 'total' => number_format((float) $order->total, 2, '.', ''),
            'delivery_fee' => number_format((float) $order->delivery_fee, 2, '.', ''),
        ], 201);
    }

    public function tracking(Request $request, Order $order): JsonResponse
    {
        abort_unless((int) $order->customer_id === $request->user()->id, 404);

        return response()->json($this->orders->tracking($order));
    }
}
