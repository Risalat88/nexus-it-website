<?php

namespace App\Http\Controllers\Manager;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Payment;
use App\Services\OrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class OrderController extends Controller
{
    public function __construct(private OrderService $orders) {}

    private const OPEN = ['pending_payment', 'pending_approval', 'accepted', 'preparing', 'ready_for_pickup', 'out_for_delivery'];

    /** Open orders with their lines and pending payment, newest first: the Manager App's queue (polled every 5–10 s). */
    public function index(): JsonResponse
    {
        $orders = Order::whereIn('status', self::OPEN)->latest('id')->limit(200)->get();
        $ids = $orders->pluck('id');
        $items = DB::table('order_items')->join('menu_items', 'menu_items.id', '=', 'order_items.menu_item_id')
            ->whereIn('order_items.order_id', $ids)->get(['order_items.order_id', 'menu_items.name', 'order_items.qty'])->groupBy('order_id');
        $brands = DB::table('virtual_brands')->pluck('name', 'id');
        $payments = Payment::whereIn('order_id', $ids)->whereIn('status', ['pending', 'auto_matched'])->with('sim:id,number')->get()->keyBy('order_id');

        return response()->json(['orders' => $orders->map(fn (Order $o) => [
            'id' => $o->id, 'status' => $o->status, 'mode' => $o->mode, 'label' => $o->label, 'payment_method' => $o->payment_method,
            'brand' => $brands[$o->virtual_brand_id] ?? null,
            'total' => $o->total, 'created_at' => $o->created_at?->toIso8601String(),
            'items' => ($items[$o->id] ?? collect())->map(fn ($i) => ['name' => $i->name, 'qty' => $i->qty])->values(),
            'payment' => ($p = $payments[$o->id] ?? null) ? [
                'id' => $p->id, 'status' => $p->status, 'amount' => $p->amount, 'trx_id' => $p->trx_id, 'sender_last4' => $p->sender_last4, 'sim_number' => $p->sim?->number,
            ] : null,
        ])->values()]);
    }

    public function accept(Order $order): JsonResponse
    {
        return response()->json(['order_id' => $order->id, 'status' => $this->orders->acceptCod($order)->status]);
    }

    public function cancel(Order $order): JsonResponse
    {
        return response()->json(['order_id' => $order->id, 'status' => $this->orders->cancel($order)->status]);
    }
}
