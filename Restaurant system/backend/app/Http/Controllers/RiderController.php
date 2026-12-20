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

    /** Status, deposit and points; works before KYC so the app can show where verification stands. */
    public function me(Request $request): JsonResponse
    {
        $profile = RiderProfile::where('user_id', $request->user()->id)->first() ?? abort(404, 'No rider profile for this account.');
        $verified = $profile->kyc_status === 'verified';

        return response()->json([
            'kyc_status' => $profile->kyc_status,
            'is_online' => (bool) $profile->is_online,
            'cod_deposit_balance' => number_format((float) $profile->cod_deposit_balance, 2, '.', ''),
            'cod_cap' => number_format((float) $profile->cod_cap, 2, '.', ''),
            'cod_headroom' => number_format(max(0, $this->riders->codHeadroom($profile)), 2, '.', ''),
            'tier' => $profile->tier,
            'tier_multipliers' => RiderService::TIER_MULTIPLIER,
            'points_balance' => (int) $profile->points_balance,
            'points_per_taka' => (float) config('system.reward_points_per_taka'),
            'active_orders' => $verified ? Order::where('rider_profile_id', $profile->id)
                ->whereIn('status', ['accepted', 'preparing', 'ready_for_pickup', 'out_for_delivery'])->orderBy('id')->get(['id', 'status'])
                ->map(fn (Order $o) => ['order_id' => $o->id, 'status' => $o->status]) : [],
        ]);
    }

    public function online(Request $request): JsonResponse
    {
        $online = $request->validate(['online' => ['required', 'boolean']])['online'];
        $profile = $this->rider($request);
        $profile->forceFill(['is_online' => $online])->save();

        return response()->json(['is_online' => (bool) $profile->is_online]);
    }

    /** Assigned rider only: pickup PIN, drop pin and customer phone while the delivery is active. */
    public function show(Request $request, Order $order): JsonResponse
    {
        $this->riders->assertAssigned($this->rider($request), $order);

        return response()->json([
            'order_id' => $order->id, 'status' => $order->status, 'pickup_pin' => $order->pickup_pin,
            'drop_lat' => $order->drop_lat, 'drop_lng' => $order->drop_lng,
            'cash_to_collect' => $order->payment_method === 'cod' ? $order->total : '0.00',
            'customer_phone' => $order->customer_id ? \App\Models\User::whereKey($order->customer_id)->value('phone') : null,
            'sla_minutes' => $order->sla_minutes,
            'picked_up_at' => $order->picked_up_at?->toIso8601String(),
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
