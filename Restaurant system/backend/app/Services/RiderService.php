<?php

namespace App\Services;

use App\Jobs\SendCustomerPush;
use App\Models\Order;
use App\Models\Payment;
use App\Models\RiderProfile;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class RiderService
{
    public const DROP_RADIUS_METRES = 100;

    public const TIER_MULTIPLIER = ['silver' => 1.0, 'gold' => 1.2, 'elite' => 1.5];

    private const OPEN_FOR_RIDERS = ['accepted', 'preparing', 'ready_for_pickup'];

    private const RIDER_ACTIVE = ['accepted', 'preparing', 'ready_for_pickup', 'out_for_delivery'];

    public function __construct(
        private OrderService $orders,
        private InventoryQuotaService $inventory,
        private RestaurantLedgerService $ledger,
    ) {}

    /** Unclaimed delivery orders for an online rider, minus COD orders the deposit/cap cannot cover; payout at the rider's tier. */
    public function gigFeed(RiderProfile $rider): Collection
    {
        if (! $rider->is_online) {
            return collect();
        }
        $headroom = $this->codHeadroom($rider);
        $multiplier = self::TIER_MULTIPLIER[$rider->tier];
        $orders = Order::whereNull('rider_profile_id')->whereIn('status', self::OPEN_FOR_RIDERS)->whereNotNull('delivery_zone_id')
            ->orderBy('accepted_at')->get()
            ->reject(fn (Order $o) => $o->payment_method === 'cod' && (float) $o->total > $headroom);
        $zones = DB::table('delivery_zones')->whereIn('id', $orders->pluck('delivery_zone_id')->unique())->get()->keyBy('id');

        return $orders->map(fn (Order $o) => [
            'order_id' => $o->id, 'status' => $o->status, 'delivery_zone_id' => $o->delivery_zone_id, 'zone' => $zones[$o->delivery_zone_id]->name,
            'payment_method' => $o->payment_method, 'cash_to_collect' => $o->payment_method === 'cod' ? $o->total : '0.00',
            'sla_minutes' => $o->sla_minutes,
            'payout_base' => number_format((float) $zones[$o->delivery_zone_id]->base_fee * $multiplier, 2, '.', ''),
            'payout_on_time_bonus' => number_format((float) $zones[$o->delivery_zone_id]->on_time_bonus * $multiplier, 2, '.', ''),
            'on_time_points' => (int) config('system.on_time_bonus_points'),
        ])->values();
    }

    public function claim(RiderProfile $rider, Order $order): Order
    {
        return DB::transaction(function () use ($rider, $order) {
            $rider = RiderProfile::whereKey($rider->id)->lockForUpdate()->first();
            $order = Order::whereKey($order->id)->lockForUpdate()->first();
            if (! $rider->is_online) {
                throw new DomainException('Go online to take orders.');
            }
            if ($order->rider_profile_id !== null) {
                throw new ConflictHttpException('Another rider already took this order.');
            }
            if (! in_array($order->status, self::OPEN_FOR_RIDERS, true) || $order->delivery_zone_id === null) {
                throw new DomainException('This order is not open for riders.');
            }
            if ($order->payment_method === 'cod' && (float) $order->total > $this->codHeadroom($rider)) {
                throw new DomainException('COD amount exceeds your deposit or cash cap.');
            }
            $order->forceFill(['rider_profile_id' => $rider->id])->save();

            return $order;
        });
    }

    /** Puts an order whose rider vanished back in the gig feed. Refused once the rider has picked it up. */
    public function unassign(Order $order): Order
    {
        return DB::transaction(function () use ($order) {
            $order = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            if (! in_array($order->status, self::OPEN_FOR_RIDERS, true)) {
                throw new DomainException("Order #{$order->id} is {$order->status}; only orders not yet picked up can be re-dispatched.");
            }
            if ($order->rider_profile_id === null) {
                throw new DomainException("Order #{$order->id} has no rider; it is already in the gig feed.");
            }
            $order->forceFill(['rider_profile_id' => null])->save();

            return $order;
        });
    }

    public function recordLocation(RiderProfile $rider, Order $order, array $fix): void
    {
        $this->assertAssigned($rider, $order, 'out_for_delivery');
        $point = [
            'lat' => $fix['lat'], 'lng' => $fix['lng'],
            'heading' => $fix['heading'] ?? null, 'speed' => $fix['speed'] ?? null,
        ];

        DB::table('order_gps_latest')->upsert([$point + ['order_id' => $order->id, 'updated_at' => now()]], ['order_id'], ['lat', 'lng', 'heading', 'speed', 'updated_at']);
        DB::table('order_gps_pings')->insert($point + ['order_id' => $order->id, 'recorded_at' => $fix['recorded_at'] ?? now()]);
    }

    /** Drop-off: within 100 m of the pin or the customer's OTP; stops GPS, pays the rider, collects COD. */
    public function deliver(RiderProfile $rider, Order $order, float $lat, float $lng, ?string $otp): Order
    {
        $order = DB::transaction(function () use ($rider, $order, $lat, $lng, $otp) {
            $order = Order::whereKey($order->id)->lockForUpdate()->first();
            $this->assertAssigned($rider, $order, 'out_for_delivery');

            $near = $order->drop_lat !== null && $this->metres($lat, $lng, (float) $order->drop_lat, (float) $order->drop_lng) <= self::DROP_RADIUS_METRES;
            if (! $near && ! ($otp !== null && hash_equals((string) $order->delivery_otp, $otp))) {
                throw new DomainException('Be within 100 m of the drop pin or enter the customer OTP.');
            }

            $onTime = now()->lte($order->picked_up_at->copy()->addMinutes((int) $order->sla_minutes));
            $this->orders->transition($order, 'delivered', ['sla_result' => $onTime ? 'on_time' : 'late']);
            DB::table('order_gps_latest')->where('order_id', $order->id)->delete();

            $zone = DB::table('delivery_zones')->find($order->delivery_zone_id);
            $profile = RiderProfile::whereKey($rider->id)->lockForUpdate()->first();
            $multiplier = self::TIER_MULTIPLIER[$profile->tier];
            [$base, $bonus] = $onTime ? [(float) $zone->base_fee, (float) $zone->on_time_bonus] : [(float) $zone->late_base_fee, 0.0];
            if ($base + $bonus > 0) {
                $this->ledger->postRiderCommission($order, round($base * $multiplier, 2), round($bonus * $multiplier, 2));
            }
            if ($onTime && ($points = config('system.on_time_bonus_points')) > 0) {
                $this->addPoints($profile, $points, 'on_time_delivery', $order->id);
            }

            if ($order->payment_method === 'cod') {
                $payment = Payment::where('order_id', $order->id)->where('method', 'cod')->where('status', 'pending')->lockForUpdate()->firstOrFail();
                $payment->forceFill(['status' => 'approved', 'received_amount' => $order->total, 'approved_at' => now()])->save();
                $this->ledger->postOrderPaid($order, $payment);
            }

            return $order;
        });

        if ($order->customer_id) {
            SendCustomerPush::dispatch($order->customer_id, "Order #{$order->id} has been delivered.");
        }

        return $order;
    }

    /** Any active dish for points: live quota + stock checked, ৳0 order, raw COGS to Rider Incentive Expense. */
    public function redeem(RiderProfile $rider, int $menuItemId): Order
    {
        $item = DB::table('menu_items')->where('id', $menuItemId)->where('is_active', true)->where('is_sold_out', false)->first()
            ?? throw new DomainException('This dish is not available.');
        $cost = (int) ceil((float) $item->price * config('system.reward_points_per_taka'));
        if (! $this->inventory->canMake($menuItemId)) {
            throw new DomainException('Not enough stock for this dish.');
        }

        return DB::transaction(function () use ($rider, $item, $cost) {
            $profile = RiderProfile::whereKey($rider->id)->lockForUpdate()->first();
            if ($profile->points_balance < $cost) {
                throw new DomainException("You need {$cost} points for this dish.");
            }

            $order = Order::forceCreate([
                'virtual_brand_id' => $item->virtual_brand_id, 'customer_id' => $profile->user_id, 'mode' => 'rider_reward',
                'label' => 'RIDER MEAL - REDEEMED BY POINTS', 'status' => 'pending_approval', 'subtotal' => 0, 'total' => 0,
            ]);
            DB::table('order_items')->insert([
                'order_id' => $order->id, 'menu_item_id' => $item->id, 'qty' => 1, 'unit_price' => 0, 'line_total' => 0,
                'created_at' => now(), 'updated_at' => now(),
            ]);

            $this->inventory->lockQuota($order);
            $this->inventory->commitQuota($order);
            $this->orders->transition($order, 'accepted', ['kot_requested_at' => now()]);
            $this->inventory->deductBomForOrder($order);
            $this->addPoints($profile, -$cost, 'meal_redemption', $order->id);

            return $order;
        });
    }

    public function codHeadroom(RiderProfile $rider): float
    {
        $carrying = (float) Order::where('rider_profile_id', $rider->id)->where('payment_method', 'cod')
            ->whereIn('status', self::RIDER_ACTIVE)->sum('total');

        return min((float) $rider->cod_deposit_balance, (float) $rider->cod_cap) - $carrying;
    }

    public function assertAssigned(RiderProfile $rider, Order $order, ?string $status = null): void
    {
        if ((int) $order->rider_profile_id !== (int) $rider->id) {
            throw new DomainException('This order is not assigned to you.');
        }
        if ($status && $order->status !== $status) {
            throw new DomainException("Order must be {$status}.");
        }
    }

    private function addPoints(RiderProfile $profile, int $points, string $reason, int $orderId): void
    {
        $balance = $profile->points_balance + $points;
        $profile->forceFill(['points_balance' => $balance])->save();
        DB::table('rider_point_txns')->insert([
            'rider_profile_id' => $profile->id, 'order_id' => $orderId, 'points' => $points, 'balance_after' => $balance, 'reason' => $reason, 'created_at' => now(),
        ]);
    }

    private function metres(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $a = sin(deg2rad($lat2 - $lat1) / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin(deg2rad($lng2 - $lng1) / 2) ** 2;

        return 2 * 6371000 * asin(min(1.0, sqrt($a)));
    }
}
