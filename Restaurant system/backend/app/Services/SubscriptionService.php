<?php

namespace App\Services;

use App\Models\MealSubscription;
use App\Models\User;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;

class SubscriptionService
{
    public const PLAN_DAYS = [15, 20, 30];

    private const CHANGEABLE = ['scheduled', 'swapped'];

    public function __construct(private InventoryQuotaService $inventory) {}

    /** Day D closes at the cutoff time on the evening of D-1. */
    public function cutoff(string $date): CarbonImmutable
    {
        return CarbonImmutable::parse($date)->subDay()->setTimeFromTimeString(config('system.subscription_cutoff'));
    }

    /** Starts pending; activation happens when the upfront payment is approved. Dishes rotate day by day. */
    public function create(User $customer, array $menuItemIds, int $planDays, string $planType, string $startDate): MealSubscription
    {
        if (! in_array($planDays, self::PLAN_DAYS, true)) {
            throw new DomainException('Plans are 15, 20 or 30 days.');
        }
        if (now()->gte($this->cutoff($startDate))) {
            throw new DomainException('Too late to start on that date; the cutoff has passed.');
        }
        $menuItemIds = array_values(array_unique($menuItemIds));
        $items = DB::table('menu_items')->whereIn('id', $menuItemIds)->where('is_active', true)->get()->keyBy('id');
        if ($items->count() !== count($menuItemIds) || $items->pluck('virtual_brand_id')->unique()->count() !== 1) {
            throw new DomainException('Pick available dishes from one brand.');
        }

        return DB::transaction(function () use ($customer, $items, $menuItemIds, $planDays, $planType, $startDate) {
            $start = CarbonImmutable::parse($startDate);
            $rotation = array_map(fn (int $d) => $menuItemIds[$d % count($menuItemIds)], range(0, $planDays - 1));
            $full = array_sum(array_map(fn (int $id) => (float) $items[$id]->price, $rotation));
            $sub = MealSubscription::forceCreate([
                'customer_id' => $customer->id, 'virtual_brand_id' => $items->first()->virtual_brand_id, 'plan_days' => $planDays,
                'plan_type' => $planType, 'status' => 'pending',
                'price' => round($full * (1 - (config('system.plan_discounts')[$planDays] ?? 0)), 2),
                'start_date' => $start->toDateString(), 'end_date' => $start->addDays($planDays - 1)->toDateString(),
            ]);
            DB::table('subscription_calendar')->insert(array_map(fn (int $d) => [
                'meal_subscription_id' => $sub->id, 'date' => $start->addDays($d)->toDateString(), 'status' => 'scheduled',
                'menu_selection_json' => json_encode([['menu_item_id' => $rotation[$d], 'qty' => 1]]), 'created_at' => now(), 'updated_at' => now(),
            ], range(0, $planDays - 1)));

            return $sub;
        });
    }

    public function calendar(MealSubscription $sub): array
    {
        return DB::table('subscription_calendar')->where('meal_subscription_id', $sub->id)->orderBy('date')
            ->get(['id', 'date', 'status', 'menu_selection_json'])
            ->map(fn ($r) => ['id' => $r->id, 'date' => $r->date, 'status' => $r->status, 'menu' => json_decode($r->menu_selection_json ?? '[]', true),
                'editable_until' => $this->cutoff($r->date)->toIso8601String()])
            ->all();
    }

    /** skip / pause move the meal to a new day after end_date; swap changes the dish. All before the evening cutoff. */
    public function changeDay(MealSubscription $sub, string $date, string $action, ?int $menuItemId = null): void
    {
        if (! in_array($sub->status, ['pending', 'active'], true)) {
            throw new DomainException('This subscription cannot be changed.');
        }
        if (now()->gte($this->cutoff($date))) {
            throw new DomainException('Changes for this day closed at '.$this->cutoff($date)->format('g:i A').' the evening before.');
        }

        DB::transaction(function () use ($sub, $date, $action, $menuItemId) {
            $sub = MealSubscription::whereKey($sub->id)->lockForUpdate()->first();
            $row = DB::table('subscription_calendar')->where('meal_subscription_id', $sub->id)->where('date', $date)->lockForUpdate()->first();
            if (! $row || ! in_array($row->status, self::CHANGEABLE, true)) {
                throw new DomainException('This day has no meal that can be changed.');
            }

            if ($action === 'swap') {
                $ok = DB::table('menu_items')->where('id', $menuItemId)->where('virtual_brand_id', $sub->virtual_brand_id)->where('is_active', true)->exists();
                if (! $ok) {
                    throw new DomainException('Swap to an active dish from the same brand.');
                }
                DB::table('subscription_calendar')->where('id', $row->id)->update([
                    'status' => 'swapped', 'menu_selection_json' => json_encode([['menu_item_id' => $menuItemId, 'qty' => 1]]), 'updated_at' => now(),
                ]);

                return;
            }

            $newEnd = CarbonImmutable::parse($sub->end_date)->addDay()->toDateString();
            DB::table('subscription_calendar')->where('id', $row->id)->update(['status' => $action === 'pause' ? 'paused' : 'skipped', 'updated_at' => now()]);
            DB::table('subscription_calendar')->insert([
                'meal_subscription_id' => $sub->id, 'date' => $newEnd, 'status' => 'scheduled',
                'menu_selection_json' => $row->menu_selection_json, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $sub->forceFill(['end_date' => $newEnd])->save();
        });
    }

    /** The customer's own scheduled day that an add-on order can ride with. */
    public function piggybackDay(User $customer, int $calendarId): object
    {
        return DB::table('subscription_calendar')->join('meal_subscriptions', 'meal_subscriptions.id', '=', 'subscription_calendar.meal_subscription_id')
            ->where('subscription_calendar.id', $calendarId)->where('meal_subscriptions.customer_id', $customer->id)
            ->where('meal_subscriptions.status', 'active')->whereIn('subscription_calendar.status', self::CHANGEABLE)
            ->where('subscription_calendar.date', '>=', today()->toDateString())
            ->first(['subscription_calendar.id', 'subscription_calendar.date', 'subscription_calendar.meal_subscription_id'])
            ?? throw new DomainException('Add-ons attach only to your upcoming subscription meals.');
    }

    /** Kitchen batch for a day: subscription meals + piggyback add-ons, and the raw ingredients they need. */
    public function prepSheet(string $date): array
    {
        $qty = $this->inventory->subscriptionReservations($date);
        $subscription = $qty;
        $addons = DB::table('order_items')->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->join('subscription_calendar', 'subscription_calendar.id', '=', 'orders.subscription_calendar_id')
            ->where('subscription_calendar.date', $date)->whereNotIn('orders.status', ['pending_payment', 'cancelled', 'voided'])
            ->groupBy('order_items.menu_item_id')->selectRaw('order_items.menu_item_id, SUM(order_items.qty) AS qty')->pluck('qty', 'menu_item_id');
        foreach ($addons as $itemId => $n) {
            $qty[$itemId] = ($qty[$itemId] ?? 0) + (int) $n;
        }

        $names = DB::table('menu_items')->whereIn('id', array_keys($qty))->pluck('name', 'id');
        $ingredients = [];
        foreach ($qty as $itemId => $n) {
            foreach ($this->inventory->portionNeeds($itemId) as $ingId => $need) {
                $ingredients[$ingId] = ($ingredients[$ingId] ?? 0.0) + $need * $n;
            }
        }
        $raw = DB::table('raw_ingredients')->whereIn('id', array_keys($ingredients))->get(['id', 'name', 'unit'])->keyBy('id');

        return [
            'date' => $date,
            'items' => collect($qty)->map(fn ($n, $id) => [
                'menu_item_id' => $id, 'name' => $names[$id] ?? null,
                'subscription_qty' => $subscription[$id] ?? 0, 'addon_qty' => (int) ($addons[$id] ?? 0), 'total_qty' => $n,
            ])->values()->all(),
            'ingredients' => collect($ingredients)->map(fn ($q, $id) => [
                'raw_ingredient_id' => $id, 'name' => $raw[$id]->name, 'unit' => $raw[$id]->unit, 'qty_needed' => round($q, 3),
            ])->values()->all(),
        ];
    }
}
