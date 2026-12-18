<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\RiderProfile;
use App\Services\RiderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RiderController extends Controller
{
    public function __construct(private RiderService $riders) {}

    public function gigs(Request $request): JsonResponse
    {
        return response()->json(['orders' => $this->riders->gigFeed($this->rider($request))]);
    }

    /** Assigned rider only: the pickup PIN and drop pin. */
    public function show(Request $request, Order $order): JsonResponse
    {
        $this->riders->assertAssigned($this->rider($request), $order);

        return response()->json([
            'order_id' => $order->id, 'status' => $order->status, 'pickup_pin' => $order->pickup_pin,
            'drop_lat' => $order->drop_lat, 'drop_lng' => $order->drop_lng,
            'cash_to_collect' => $order->payment_method === 'cod' ? $order->total : '0.00',
        ]);
    }

    public function claim(Request $request, Order $order): JsonResponse
    {
        $order = $this->riders->claim($this->rider($request), $order);

        return response()->json(['order_id' => $order->id, 'status' => $order->status]);
    }

    public function location(Request $request, Order $order): JsonResponse
    {
        $fix = $request->validate([
            'lat' => ['required', 'numeric', 'between:-90,90'],
            'lng' => ['required', 'numeric', 'between:-180,180'],
            'heading' => ['nullable', 'integer', 'between:0,359'],
            'speed' => ['nullable', 'numeric', 'between:0,300'],
            'recorded_at' => ['nullable', 'date', 'before_or_equal:now'],
        ]);
        $this->riders->recordLocation($this->rider($request), $order, $fix);

        return response()->json(status: 204);
    }

    public function deliver(Request $request, Order $order): JsonResponse
    {
        $data = $request->validate([
            'lat' => ['required', 'numeric', 'between:-90,90'],
            'lng' => ['required', 'numeric', 'between:-180,180'],
            'otp' => ['nullable', 'digits:4'],
        ]);
        $order = $this->riders->deliver($this->rider($request), $order, (float) $data['lat'], (float) $data['lng'], $data['otp'] ?? null);

        return response()->json(['order_id' => $order->id, 'status' => $order->status, 'sla_result' => $order->sla_result]);
    }

    public function redeem(Request $request): JsonResponse
    {
        $itemId = $request->validate(['menu_item_id' => ['required', 'integer']])['menu_item_id'];
        $order = $this->riders->redeem($this->rider($request), $itemId);

        return response()->json(['order_id' => $order->id, 'label' => $order->label, 'status' => $order->status], 201);
    }

    private function rider(Request $request): RiderProfile
    {
        return RiderProfile::where('user_id', $request->user()->id)->where('kyc_status', 'verified')->first()
            ?? abort(403, 'Rider KYC is not verified.');
    }
}
