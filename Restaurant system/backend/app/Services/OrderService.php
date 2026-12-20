<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Payment;
use App\Models\TenantLicense;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

class OrderService
{
    public const FLOW = [
        'pending_payment' => ['pending_approval', 'cancelled'],
        'pending_approval' => ['accepted', 'cancelled'],
        'accepted' => ['preparing', 'voided'],
        'preparing' => ['ready_for_pickup', 'voided'],
        'ready_for_pickup' => ['out_for_delivery', 'delivered', 'voided'],
        'out_for_delivery' => ['delivered', 'voided'],
        'delivered' => ['voided'],
    ];

    private const STAMPS = [
        'accepted' => 'accepted_at',
        'ready_for_pickup' => 'ready_at',
        'out_for_delivery' => 'picked_up_at',
        'delivered' => 'delivered_at',
    ];

    public function __construct(private InventoryQuotaService $inventory, private SubscriptionService $subscriptions, private RestaurantLedgerService $ledger) {}

    public function transition(Order $order, string $to, array $extra = []): Order
    {
        if (! in_array($to, self::FLOW[$order->status] ?? [], true)) {
            throw new DomainException("Order cannot move from {$order->status} to {$to}.");
        }

        $order->forceFill(['status' => $to] + (isset(self::STAMPS[$to]) ? [self::STAMPS[$to] => now()] : []) + $extra)->save();
        if ($to === 'ready_for_pickup') {
            $this->inventory->deductBomForOrder($order); // the food is cooked: stock and COGS follow
        }

        return $order;
    }

    /** Takeaway handed over at the counter; a COD order's cash is taken there and posted. */
    public function completePickup(Order $order, User $staff): Order
    {
        return DB::transaction(function () use ($order, $staff) {
            $order = Order::whereKey($order->id)->lockForUpdate()->first();
            if ($order->delivery_zone_id !== null) {
                throw new DomainException('Delivery orders are completed by the rider.');
            }
            $this->transition($order, 'delivered');
            if ($order->mode === 'on_demand' && $order->payment_method === 'cod') {
                $payment = Payment::where('order_id', $order->id)->where('method', 'cod')->where('status', 'pending')->lockForUpdate()->first();
                if ($payment) {
                    $payment->forceFill(['status' => 'approved', 'received_amount' => $order->total, 'approved_by' => $staff->id, 'approved_at' => now()])->save();
                    $this->ledger->postOrderPaid($order, $payment);
                }
            }

            return $order;
        });
    }

    /**
     * @param  array{items: list<array{menu_item_id: int, qty: int, combo_option_ids?: list<int>}>, payment_method: string,
     *               delivery_zone_id?: int|null, drop_lat?: float|null, drop_lng?: float|null, subscription_calendar_id?: int|null}  $data
     */
    public function place(User $customer, array $data): Order
    {
        return DB::transaction(function () use ($customer, $data) {
            [$lines, $subtotal, $byBrand] = $this->priceLines($data['items']);

            $zone = isset($data['delivery_zone_id']) ? DB::table('delivery_zones')->where('id', $data['delivery_zone_id'])->where('is_active', true)->first() : null;
            $fee = (float) ($zone->base_fee ?? 0);
            $piggyback = isset($data['subscription_calendar_id']) ? $this->subscriptions->piggybackDay($customer, $data['subscription_calendar_id']) : null;
            if ($piggyback && now()->lt($this->subscriptions->cutoff($piggyback->date))) {
                $fee = 0.0; // rides with the subscription delivery
            }
            $subtotal = round($subtotal, 2);
            $vat = round($subtotal * config('system.vat_rate'), 2);

            arsort($byBrand);
            $order = Order::forceCreate([
                // Primary cost center = brand with the biggest share; the ledger splits revenue per brand.
                'virtual_brand_id' => array_key_first($byBrand),
                'customer_id' => $customer->id,
                'delivery_zone_id' => $zone?->id,
                'drop_lat' => $data['drop_lat'] ?? null,
                'drop_lng' => $data['drop_lng'] ?? null,
                'meal_subscription_id' => $piggyback?->meal_subscription_id,
                'subscription_calendar_id' => $piggyback?->id,
                'mode' => 'on_demand',
                'payment_method' => $data['payment_method'],
                'status' => $data['payment_method'] === 'cod' ? 'pending_approval' : 'pending_payment',
                'subtotal' => $subtotal,
                'delivery_fee' => $fee,
                'vat_amount' => $vat,
                'total' => round($subtotal + $fee + $vat, 2),
                'sla_minutes' => $zone?->sla_minutes,
                'pickup_pin' => $this->code(),
                'delivery_otp' => $this->code(),
            ]);
            DB::table('order_items')->insert(array_map(fn ($l) => $l + ['order_id' => $order->id, 'created_at' => now(), 'updated_at' => now()], $lines));

            if ($data['payment_method'] === 'cod') {
                Payment::forceCreate(['order_id' => $order->id, 'method' => 'cod', 'amount' => $order->total, 'status' => 'pending']);
                if ($this->usesTodaysQuota($order)) {
                    $this->inventory->lockQuota($order);
                }
            }

            return $order;
        });
    }

    /** @return array{0: list<array<string, mixed>>, 1: float, 2: array<int, float>} order_items rows, subtotal, total per brand */
    private function priceLines(array $items): array
    {
        $menu = DB::table('menu_items')->whereIn('id', array_column($items, 'menu_item_id'))
            ->where('is_active', true)->where('is_sold_out', false)->get()->keyBy('id');
        if ($menu->count() !== count(array_unique(array_column($items, 'menu_item_id')))) {
            throw new DomainException('Some items are no longer available.');
        }

        $lines = [];
        $subtotal = 0.0;
        $byBrand = [];
        foreach ($items as $line) {
            $optionIds = $line['combo_option_ids'] ?? [];
            $unit = (float) $menu[$line['menu_item_id']]->price + $this->comboExtra($line['menu_item_id'], $optionIds);
            $subtotal += $unit * $line['qty'];
            $brand = $menu[$line['menu_item_id']]->virtual_brand_id;
            $byBrand[$brand] = ($byBrand[$brand] ?? 0) + $unit * $line['qty'];
            $lines[] = [
                'menu_item_id' => $line['menu_item_id'], 'qty' => $line['qty'], 'unit_price' => round($unit, 2),
                'line_total' => round($unit * $line['qty'], 2), 'options_json' => $optionIds ? json_encode(['combo_option_ids' => $optionIds]) : null,
            ];
        }

        return [$lines, $subtotal, $byBrand];
    }

    /** Client PC table order: fired straight to the kitchen, paid at the table when the guests leave. */
    public function placeDineIn(array $data): Order
    {
        return DB::transaction(function () use ($data) {
            [$lines, $subtotal, $byBrand] = $this->priceLines($data['items']);
            $subtotal = round($subtotal, 2);
            $vat = round($subtotal * config('system.vat_rate'), 2);
            arsort($byBrand);
            $order = Order::forceCreate([
                'virtual_brand_id' => array_key_first($byBrand),
                'mode' => 'dine_in',
                'payment_method' => 'cod',
                'label' => 'Table '.$data['table'],
                'client_ref' => $data['client_ref'],
                'status' => 'accepted',
                'accepted_at' => now(),
                'kot_requested_at' => now(),
                'subtotal' => $subtotal,
                'vat_amount' => $vat,
                'total' => round($subtotal + $vat, 2),
            ]);
            DB::table('order_items')->insert(array_map(fn ($l) => $l + ['order_id' => $order->id, 'created_at' => now(), 'updated_at' => now()], $lines));
            $this->commitQuotaFor($order);

            return $order;
        });
    }

    /** Cash at the counter for the whole check (split bills are split on paper); serves the order and uses up its ingredients. */
    public function settleDineIn(Order $order, User $cashier): Order
    {
        return DB::transaction(function () use ($order, $cashier) {
            $order = Order::whereKey($order->id)->lockForUpdate()->first();
            if ($order->mode !== 'dine_in' || in_array($order->status, ['cancelled', 'voided'], true)) {
                throw new DomainException('Only open table orders can be settled.');
            }
            if (Payment::where('order_id', $order->id)->where('status', 'approved')->exists()) {
                return $order;
            }
            $payment = Payment::forceCreate([
                'order_id' => $order->id, 'method' => 'cod', 'amount' => $order->total, 'received_amount' => $order->total,
                'status' => 'approved', 'approved_by' => $cashier->id, 'approved_at' => now(),
            ]);
            $this->ledger->postOrderPaid($order, $payment);
            foreach (['preparing', 'ready_for_pickup', 'delivered'] as $next) {
                if (in_array($next, self::FLOW[$order->status] ?? [], true)) {
                    $this->transition($order, $next);
                }
            }
            $this->inventory->deductBomForOrder($order);

            return $order;
        });
    }

    /** Manager accepts a COD order (TrxID orders are accepted by TrxIdGateway::approve). */
    public function acceptCod(Order $order): Order
    {
        return DB::transaction(function () use ($order) {
            $order = Order::whereKey($order->id)->lockForUpdate()->first();
            if ($order->payment_method !== 'cod') {
                throw new DomainException('Only COD orders are accepted here.');
            }
            $this->commitQuotaFor($order);

            return $this->transition($order, 'accepted', ['kot_requested_at' => now()]);
        });
    }

    public function commitQuotaFor(Order $order): void
    {
        if ($this->usesTodaysQuota($order)) {
            $this->inventory->secureAndCommit($order);
        }
    }

    /** Before acceptance only; later stops are voids with a ledger reversal. */
    public function cancel(Order $order): Order
    {
        return DB::transaction(function () use ($order) {
            $order = Order::whereKey($order->id)->lockForUpdate()->first();
            $this->transition($order, 'cancelled');
            $this->inventory->releaseOrderLock($order);
            Payment::where('order_id', $order->id)->whereIn('status', ['pending', 'auto_matched'])->update(['status' => 'rejected']);

            return $order;
        });
    }

    /** Kitchen App / Client PC: rider's PIN ends prep, starts the road SLA and unlocks GPS. */
    public function handover(Order $order, string $pin): Order
    {
        return DB::transaction(function () use ($order, $pin) {
            $order = Order::whereKey($order->id)->lockForUpdate()->first();
            if ($order->status !== 'ready_for_pickup' || $order->rider_profile_id === null) {
                throw new DomainException('Order is not ready for a rider handover.');
            }
            if (! hash_equals((string) $order->pickup_pin, $pin)) {
                throw new DomainException('Wrong pickup PIN.');
            }

            return $this->transition($order, 'out_for_delivery');
        });
    }

    /** Owning customer's view. Rider coordinates only while out for delivery. */
    public function tracking(Order $order): array
    {
        $out = $order->status === 'out_for_delivery';
        $gps = $out ? app(GpsRelayService::class)->latest($order) : null;
        $eta = match (true) {
            $out && $order->picked_up_at && $order->sla_minutes => max(0, (int) ceil(now()->diffInMinutes($order->picked_up_at->copy()->addMinutes($order->sla_minutes), false))),
            in_array($order->status, ['accepted', 'preparing', 'ready_for_pickup'], true) => $order->sla_minutes,
            default => null,
        };

        return [
            'order_id' => $order->id,
            'status' => $order->status,
            'label' => $order->label,
            'total' => $order->total,
            'timeline' => collect(['placed' => $order->created_at, 'accepted' => $order->accepted_at, 'ready' => $order->ready_at,
                'picked_up' => $order->picked_up_at, 'delivered' => $order->delivered_at])
                ->map(fn ($at) => $at ? \Illuminate\Support\Carbon::parse($at)->toIso8601String() : null),
            'drop' => $order->drop_lat === null ? null : ['lat' => (float) $order->drop_lat, 'lng' => (float) $order->drop_lng],
            'eta_minutes' => $eta,
            'maps_provider' => TenantLicense::current()->maps_provider,
            'delivery_otp' => $out ? $order->delivery_otp : null,
            'rider_location' => $gps ? [
                'lat' => (float) $gps->lat, 'lng' => (float) $gps->lng,
                'heading' => $gps->heading, 'speed' => $gps->speed === null ? null : (float) $gps->speed, 'updated_at' => $gps->updated_at,
            ] : null,
        ];
    }

    /** Combo picks must come from the item's own groups, be in stock, and fit each group's min/max. */
    private function comboExtra(int $menuItemId, array $optionIds): float
    {
        $groups = DB::table('combo_groups')->where('menu_item_id', $menuItemId)->get()->keyBy('id');
        if ($groups->isEmpty() && $optionIds === []) {
            return 0.0;
        }
        $options = DB::table('combo_options')->whereIn('id', $optionIds)->whereIn('combo_group_id', $groups->keys())
            ->where('is_sold_out', false)->get();
        if ($options->count() !== count(array_unique($optionIds))) {
            throw new DomainException('Some combo choices are unavailable.');
        }
        foreach ($groups as $group) {
            $picked = $options->where('combo_group_id', $group->id)->count();
            if ($picked < $group->min_select || $picked > $group->max_select) {
                throw new DomainException("Pick {$group->min_select}-{$group->max_select} for {$group->name}.");
            }
        }

        return (float) $options->sum('extra_price');
    }

    public function usesTodaysQuota(Order $order): bool
    {
        // Piggyback add-ons for a later day are cooked in that day's batch (see the prep sheet), not from today's pool.
        return $order->subscription_calendar_id === null
            || DB::table('subscription_calendar')->where('id', $order->subscription_calendar_id)->value('date') <= today()->toDateString();
    }

    private function code(): string
    {
        return str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);
    }
}
