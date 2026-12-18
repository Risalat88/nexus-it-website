<?php

namespace App\Http\Controllers\Manager;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\OrderService;
use Illuminate\Http\JsonResponse;

class OrderController extends Controller
{
    public function __construct(private OrderService $orders) {}

    public function accept(Order $order): JsonResponse
    {
        return response()->json(['order_id' => $order->id, 'status' => $this->orders->acceptCod($order)->status]);
    }

    public function cancel(Order $order): JsonResponse
    {
        return response()->json(['order_id' => $order->id, 'status' => $this->orders->cancel($order)->status]);
    }
}
