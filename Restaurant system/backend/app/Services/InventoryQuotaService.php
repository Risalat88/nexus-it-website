<?php

namespace App\Services;

use App\Jobs\SendOwnerSms;
use App\Models\Order;
use App\Models\PantryRestock;
use App\Models\StockWastageLog;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class InventoryQuotaService
{
    /** Planning buffer on top of each BOM line's wastage_pct (3-5% band). */
    public const SAFETY_BUFFER = 0.04;

    private const SALES_WINDOW_DAYS = 7;

    // Matches the apps' 5-10s polling; writes below forget it sooner.
    private const AVAILABILITY_TTL_SECONDS = 10;

    private const RESERVING_DAY_STATUSES = ['scheduled', 'swapped'];

    public function __construct(private RestaurantLedgerService $ledger) {}

    /**
     * @param  array{paid_via: string, mfs_personal_sim_id?: int|null, supplier_name?: string|null, invoice_no?: string|null,
     *               lines: list<array{raw_ingredient_id: int, qty: numeric-string|float, unit_cost: numeric-string|float}>}  $data
     */
    public function logPantryRestock(array $data, User $receivedBy): array
    {
        DB::transaction(function () use ($data, $receivedBy) {
            $restock = PantryRestock::forceCreate([
                'supplier_name' => $data['supplier_name'] ?? null,
                'invoice_no' => $data['invoice_no'] ?? null,
                'paid_via' => $data['paid_via'],
                'mfs_personal_sim_id' => $data['mfs_personal_sim_id'] ?? null,
                'received_by' => $receivedBy->id,
                'received_at' => now(),
            ]);

            $total = 0.0;
            foreach (collect($data['lines'])->sortBy('raw_ingredient_id') as $line) {
                $qty = (float) $line['qty'];
                $cost = (float) $line['unit_cost'];
                $ing = DB::table('raw_ingredients')->where('id', $line['raw_ingredient_id'])->lockForUpdate()->first();
                $onHand = max(0.0, (float) $ing->current_qty);
                DB::table('raw_ingredients')->where('id', $ing->id)->update([
                    'current_qty' => round((float) $ing->current_qty + $qty, 3),
                    'avg_cost' => round(($onHand * (float) $ing->avg_cost + $qty * $cost) / ($onHand + $qty), 2),
                    'updated_at' => now(),
                ]);
                $lineTotal = round($qty * $cost, 2);
                $total += $lineTotal;
                DB::table('pantry_restock_lines')->insert([
                    'pantry_restock_id' => $restock->id, 'raw_ingredient_id' => $ing->id, 'qty' => $qty,
                    'unit_cost' => $cost, 'line_total' => $lineTotal, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }

            $restock->forceFill(['total_cost' => round($total, 2)])->save();
            $this->ledger->postPantryRestock($restock);
        });

        $this->checkAlarms();

        return $this->estimateCapacity();
    }

    public function logWastage(int $rawIngredientId, float $qty, string $reason, User $loggedBy): StockWastageLog
    {
        $log = DB::transaction(function () use ($rawIngredientId, $qty, $reason, $loggedBy) {
            $ing = DB::table('raw_ingredients')->where('id', $rawIngredientId)->lockForUpdate()->first();
            DB::table('raw_ingredients')->where('id', $ing->id)->update(['current_qty' => round((float) $ing->current_qty - $qty, 3), 'updated_at' => now()]);
            $log = StockWastageLog::forceCreate([
                'raw_ingredient_id' => $ing->id, 'qty' => $qty, 'cost' => round($qty * (float) $ing->avg_cost, 2),
                'reason' => $reason, 'logged_by' => $loggedBy->id, 'logged_at' => now(),
            ]);
            if ((float) $log->cost > 0) {
                $this->ledger->postWastage($log);
            }

            return $log;
        });

        $this->checkAlarms();

        return $log;
    }

    /** Suggested on_demand_qty per active dish/combo after subscription reservations are taken out first. */
    public function estimateCapacity(?string $date = null): array
    {
        $date ??= today()->toDateString();
        $stock = DB::table('raw_ingredients')->get(['id', 'name', 'current_qty'])->keyBy('id');
        $available = $stock->map(fn ($s) => max(0.0, (float) $s->current_qty))->all();

        $reserved = $this->subscriptionReservations($date);
        foreach ($reserved as $itemId => $qty) {
            foreach ($this->portionNeeds($itemId) as $ingId => $need) {
                $available[$ingId] = max(0.0, ($available[$ingId] ?? 0.0) - $need * $qty);
            }
        }

        $sold = DB::table('order_items')->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.created_at', '>=', now()->subDays(self::SALES_WINDOW_DAYS))->whereNotIn('orders.status', ['cancelled', 'voided'])
            ->groupBy('order_items.menu_item_id')->selectRaw('order_items.menu_item_id, SUM(order_items.qty) AS qty')
            ->pluck('qty', 'menu_item_id');

        $items = DB::table('menu_items')->where('is_active', true)->orderBy('id')->get(['id', 'name']);
        $needs = $weights = $demand = [];
        foreach ($items as $item) {
            $needs[$item->id] = array_map(fn ($q) => $q * (1 + self::SAFETY_BUFFER), $this->portionNeeds($item->id));
            // Recent sales drive the split of shared ingredients; unsold items keep a default weight of 1.
            $weights[$item->id] = max(1.0, (float) ($sold[$item->id] ?? 0));
            foreach (array_keys($needs[$item->id]) as $ingId) {
                $demand[$ingId] = ($demand[$ingId] ?? 0.0) + $weights[$item->id];
            }
        }

        return $items->map(function ($item) use ($needs, $weights, $demand, $available, $stock, $reserved) {
            $max = $suggested = null;
            $bottleneck = null;
            foreach ($needs[$item->id] as $ingId => $need) {
                $alone = (int) floor(($available[$ingId] ?? 0.0) / $need + 1e-9);
                $share = (int) floor(($available[$ingId] ?? 0.0) * $weights[$item->id] / $demand[$ingId] / $need + 1e-9);
                if ($max === null || $alone < $max) {
                    [$max, $bottleneck] = [$alone, $ingId];
                }
                $suggested = $suggested === null ? $share : min($suggested, $share);
            }

            return [
                'menu_item_id' => $item->id,
                'name' => $item->name,
                'max_portions' => $max,
                'bottleneck' => $bottleneck === null ? null : ['raw_ingredient_id' => $bottleneck, 'name' => $stock[$bottleneck]->name],
                'subscription_reserved_qty' => $reserved[$item->id] ?? 0,
                'suggested_on_demand_qty' => $suggested,
            ];
        })->all();
    }

    /** One-tap publish: writes the day's quota per item, keeping qty already locked or committed. */
    /** @param  array<int, int|null>  $onDemandByItem  null keeps the item's current on_demand_qty */
    public function publishQuotas(string $date, array $onDemandByItem): void
    {
        $reserved = $this->subscriptionReservations($date);

        DB::transaction(function () use ($date, $onDemandByItem, $reserved) {
            foreach ($onDemandByItem as $itemId => $onDemand) {
                $q = DB::table('daily_quotas')->where('date', $date)->where('menu_item_id', $itemId)->lockForUpdate()->first();
                $onDemand ??= $q->on_demand_qty ?? 0;
                $res = $reserved[$itemId] ?? 0;
                $held = $q ? $q->total_qty - $q->subscription_reserved_qty - $q->on_demand_qty : 0;
                DB::table('daily_quotas')->updateOrInsert(
                    ['date' => $date, 'menu_item_id' => $itemId],
                    ['subscription_reserved_qty' => $res, 'on_demand_qty' => (int) $onDemand, 'total_qty' => $res + (int) $onDemand + $held,
                        'updated_at' => now()] + ($q ? [] : ['soft_locked_qty' => 0, 'created_at' => now()]),
                );
            }
        });

        $this->checkAlarms();
    }

    /** Morning cron: refreshes each quota's subscription_reserved_qty for the day, leaving on-demand untouched. */
    public function reserveSubscriptionQuotas(string $date): void
    {
        $items = array_unique([
            ...array_keys($this->subscriptionReservations($date)),
            ...DB::table('daily_quotas')->where('date', $date)->pluck('menu_item_id')->all(),
        ]);

        $this->publishQuotas($date, array_fill_keys($items, null));
    }

    /** Moves the order's qty from on_demand to soft_locked for $ttlMinutes; 409 if any item is short. */
    public function lockQuota(Order $order, int $ttlMinutes = 12): ?CarbonImmutable
    {
        if ($order->mode === 'subscription') {
            return null; // served from subscription_reserved_qty, not the on-demand pool
        }

        $expiresAt = DB::transaction(function () use ($order, $ttlMinutes) {
            $wanted = DB::table('order_items')->where('order_id', $order->id)->groupBy('menu_item_id')
                ->selectRaw('menu_item_id, SUM(qty) AS qty')->pluck('qty', 'menu_item_id');
            $quotas = DB::table('daily_quotas')->where('date', today()->toDateString())->whereIn('menu_item_id', $wanted->keys())
                ->orderBy('id')->lockForUpdate()->get()->keyBy('menu_item_id');

            if (DB::table('quota_locks')->where('order_id', $order->id)->exists()) {
                throw new ConflictHttpException('Quota is already locked for this order.');
            }
            foreach ($wanted as $itemId => $qty) {
                if (! isset($quotas[$itemId]) || $quotas[$itemId]->on_demand_qty < $qty) {
                    throw new ConflictHttpException("Not enough quota left for menu item {$itemId}.");
                }
            }

            $expiresAt = CarbonImmutable::now()->addMinutes($ttlMinutes);
            foreach ($wanted as $itemId => $qty) {
                $qty = (int) $qty;
                DB::table('daily_quotas')->where('id', $quotas[$itemId]->id)->update([
                    'on_demand_qty' => DB::raw("on_demand_qty - {$qty}"), 'soft_locked_qty' => DB::raw("soft_locked_qty + {$qty}"), 'updated_at' => now(),
                ]);
                DB::table('quota_locks')->insert([
                    'daily_quota_id' => $quotas[$itemId]->id, 'order_id' => $order->id, 'qty' => $qty,
                    'expires_at' => $expiresAt, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }

            return $expiresAt;
        });
        $this->forgetAvailability();

        return $expiresAt;
    }

    /** On order approval: the soft lock becomes a committed sale. */
    public function commitQuota(Order $order): void
    {
        DB::transaction(function () use ($order) {
            $locks = DB::table('quota_locks')->where('order_id', $order->id)->lockForUpdate()->get();
            if ($locks->isEmpty()) {
                throw new ConflictHttpException('No active quota lock for this order (it may have expired).');
            }
            foreach ($locks as $lock) {
                DB::table('daily_quotas')->where('id', $lock->daily_quota_id)->update(['soft_locked_qty' => DB::raw("soft_locked_qty - {$lock->qty}"), 'updated_at' => now()]);
            }
            DB::table('quota_locks')->whereIn('id', $locks->pluck('id'))->delete();
        });

        $this->checkAlarms();
    }

    /** Commits the order's lock, taking a fresh one first if it expired; 409 if the dish sold out meanwhile. */
    public function secureAndCommit(Order $order): void
    {
        DB::transaction(function () use ($order) {
            if (! DB::table('quota_locks')->where('order_id', $order->id)->exists()) {
                $this->lockQuota($order);
            }
            $this->commitQuota($order);
        });
    }

    /** Cron: returns expired soft locks to the on-demand pool. */
    public function releaseExpiredLocks(): int
    {
        return $this->releaseLocks(DB::table('quota_locks')->where('expires_at', '<=', now()));
    }

    /** Cancelled order: returns its soft lock (if any) to the pool. */
    public function releaseOrderLock(Order $order): int
    {
        return $this->releaseLocks(DB::table('quota_locks')->where('order_id', $order->id));
    }

    public function canMake(int $menuItemId, int $qty = 1): bool
    {
        $stock = DB::table('raw_ingredients')->pluck('current_qty', 'id');

        return collect($this->portionNeeds($menuItemId))->every(fn ($need, $ingId) => (float) ($stock[$ingId] ?? 0) >= $need * $qty);
    }

    private function releaseLocks(\Illuminate\Database\Query\Builder $query): int
    {
        $released = DB::transaction(function () use ($query) {
            $locks = $query->orderBy('daily_quota_id')->lockForUpdate()->get();
            foreach ($locks as $lock) {
                DB::table('daily_quotas')->where('id', $lock->daily_quota_id)->update([
                    'on_demand_qty' => DB::raw("on_demand_qty + {$lock->qty}"), 'soft_locked_qty' => DB::raw("soft_locked_qty - {$lock->qty}"), 'updated_at' => now(),
                ]);
            }
            DB::table('quota_locks')->whereIn('id', $locks->pluck('id'))->delete();

            return $locks->count();
        });

        if ($released) {
            $this->checkAlarms();
        }

        return $released;
    }

    /** Takes raw stock for the order's BOM and posts COGS (or rider-incentive expense for reward meals). Once per order. */
    public function deductBomForOrder(Order $order): void
    {
        DB::transaction(function () use ($order) {
            $order = Order::whereKey($order->id)->lockForUpdate()->first();
            if ($order->bom_deducted_at !== null) {
                return;
            }
            $use = [];
            foreach (DB::table('order_items')->where('order_id', $order->id)->get() as $line) {
                $options = json_decode($line->options_json ?? 'null', true)['combo_option_ids'] ?? null;
                foreach ($this->portionNeeds($line->menu_item_id, $options) as $ingId => $need) {
                    $use[$ingId] = ($use[$ingId] ?? 0.0) + $need * $line->qty;
                }
            }
            ksort($use);

            $cogs = 0.0;
            foreach ($use as $ingId => $qty) {
                $ing = DB::table('raw_ingredients')->where('id', $ingId)->lockForUpdate()->first();
                DB::table('raw_ingredients')->where('id', $ingId)->update(['current_qty' => round((float) $ing->current_qty - $qty, 3), 'updated_at' => now()]);
                $cogs += $qty * (float) $ing->avg_cost;
            }

            if (round($cogs, 2) > 0) {
                $order->mode === 'rider_reward'
                    ? $this->ledger->postRiderMealRedemption($order, round($cogs, 2))
                    : $this->ledger->postBomCogs($order, round($cogs, 2));
            }
            $order->forceFill(['bom_deducted_at' => now()])->save();
        });

        $this->checkAlarms();
    }

    /** Amber: at/below threshold (queues owner SMS). Red: qty <= 0 on an ingredient or today's quota; flips sold_out. */
    public function checkAlarms(): void
    {
        foreach (DB::table('raw_ingredients')->get() as $ing) {
            $qty = (float) $ing->current_qty;
            $tier = $qty <= 0 ? 'red' : ($qty <= (float) $ing->low_stock_threshold ? 'amber' : null);
            $this->syncAlarm('raw_ingredient_id', $ing->id, $tier, "Low stock: {$ing->name} at {$qty} {$ing->unit}");
        }
        foreach (DB::table('daily_quotas')->where('date', today()->toDateString())->get() as $quota) {
            $this->syncAlarm('daily_quota_id', $quota->id, $quota->on_demand_qty <= 0 ? 'red' : null, '');
        }

        $this->refreshSoldOut();
        $this->forgetAvailability();
    }

    public function forgetAvailability(): void
    {
        Cache::forget('menu_availability:'.today()->toDateString());
    }

    /** Public menu: today's published dishes (those with a quota row). No costs or stock levels. */
    public function availability(): array
    {
        return Cache::remember('menu_availability:'.today()->toDateString(), self::AVAILABILITY_TTL_SECONDS, fn () => $this->freshAvailability());
    }

    private function freshAvailability(): array
    {
        $quotas = DB::table('daily_quotas')->where('date', today()->toDateString())->pluck('on_demand_qty', 'menu_item_id');
        $brands = DB::table('virtual_brands')->pluck('name', 'id');
        $groups = DB::table('combo_groups')->orderBy('sort_order')->orderBy('id')->get()->groupBy('menu_item_id');
        $options = DB::table('combo_options')->join('menu_items', 'menu_items.id', '=', 'combo_options.menu_item_id')
            ->orderBy('combo_options.sort_order')->orderBy('combo_options.id')
            ->get(['combo_options.id', 'combo_options.combo_group_id', 'combo_options.extra_price', 'combo_options.is_sold_out',
                'menu_items.id AS menu_item_id', 'menu_items.name', 'menu_items.kcal', 'menu_items.protein_g'])
            ->groupBy('combo_group_id');

        return DB::table('menu_items')->where('is_active', true)->whereIn('id', $quotas->keys())->orderBy('virtual_brand_id')->orderBy('id')
            ->get(['id', 'virtual_brand_id', 'name', 'price', 'kcal', 'protein_g', 'is_combo', 'is_sold_out'])
            ->map(fn ($item) => [
                'menu_item_id' => $item->id,
                'virtual_brand_id' => $item->virtual_brand_id,
                'brand' => $brands[$item->virtual_brand_id] ?? null,
                'name' => $item->name,
                'price' => number_format((float) $item->price, 2, '.', ''),
                'kcal' => $item->kcal,
                'protein_g' => $item->protein_g === null ? null : (float) $item->protein_g,
                'remaining_qty' => (int) $quotas[$item->id],
                'sold_out' => (bool) $item->is_sold_out || $quotas[$item->id] <= 0,
                'combo_groups' => $item->is_combo ? ($groups[$item->id] ?? collect())->map(fn ($g) => [
                    'combo_group_id' => $g->id, 'name' => $g->name, 'min' => $g->min_select, 'max' => $g->max_select,
                    'options' => ($options[$g->id] ?? collect())->map(fn ($o) => [
                        'combo_option_id' => $o->id, 'menu_item_id' => $o->menu_item_id, 'name' => $o->name,
                        'extra_price' => number_format((float) $o->extra_price, 2, '.', ''), 'kcal' => $o->kcal,
                        'protein_g' => $o->protein_g === null ? null : (float) $o->protein_g, 'sold_out' => (bool) $o->is_sold_out,
                    ])->values()->all(),
                ])->values()->all() : [],
            ])->all();
    }

    private function syncAlarm(string $column, int $id, ?string $tier, string $sms): void
    {
        $open = DB::table('stock_alarms')->where($column, $id)->where('status', '!=', 'resolved');
        (clone $open)->when($tier, fn ($q) => $q->where('tier', '!=', $tier))->update(['status' => 'resolved', 'resolved_at' => now(), 'updated_at' => now()]);

        if ($tier && ! (clone $open)->where('tier', $tier)->exists()) {
            DB::table('stock_alarms')->insert([
                $column => $id, 'tier' => $tier, 'status' => 'open', 'triggered_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($tier === 'amber') {
                SendOwnerSms::dispatch($sms);
            }
        }
    }

    /** Sold out = needs an ingredient at <= 0; combo options follow their dish; combos follow their required groups. */
    private function refreshSoldOut(): void
    {
        $out = DB::table('raw_ingredients')->where('current_qty', '<=', 0)->pluck('id');
        $items = DB::table('recipe_bom_lines')->whereIn('raw_ingredient_id', $out)->whereNotNull('menu_item_id')->pluck('menu_item_id');
        $options = DB::table('recipe_bom_lines')->whereIn('raw_ingredient_id', $out)->whereNotNull('combo_option_id')->pluck('combo_option_id')
            ->merge(DB::table('combo_options')->whereIn('menu_item_id', $items)->pluck('id'));

        // Only rows that flip are written, so their updated_at tells the Client PC what changed.
        DB::table('combo_options')->where('is_sold_out', true)->whereNotIn('id', $options)->update(['is_sold_out' => false, 'updated_at' => now()]);
        DB::table('combo_options')->where('is_sold_out', false)->whereIn('id', $options)->update(['is_sold_out' => true, 'updated_at' => now()]);

        $combos = DB::table('combo_groups')->where('min_select', '>', 0)->get()->filter(fn ($g) => DB::table('combo_options')
            ->where('combo_group_id', $g->id)->where('is_sold_out', false)->count() < $g->min_select)->pluck('menu_item_id');

        $soldOut = $items->merge($combos)->unique();
        DB::table('menu_items')->where('is_sold_out', true)->whereNotIn('id', $soldOut)->update(['is_sold_out' => false, 'updated_at' => now()]);
        DB::table('menu_items')->where('is_sold_out', false)->whereIn('id', $soldOut)->update(['is_sold_out' => true, 'updated_at' => now()]);
    }

    /** Active subscription meals per menu item for $date; menu_selection_json is [{menu_item_id, qty}]. */
    public function subscriptionReservations(string $date): array
    {
        $reserved = [];
        DB::table('subscription_calendar')->join('meal_subscriptions', 'meal_subscriptions.id', '=', 'subscription_calendar.meal_subscription_id')
            ->where('subscription_calendar.date', $date)->whereIn('subscription_calendar.status', self::RESERVING_DAY_STATUSES)
            ->where('meal_subscriptions.status', 'active')->pluck('subscription_calendar.menu_selection_json')
            ->each(function ($json) use (&$reserved) {
                foreach (json_decode($json ?? '[]', true) ?: [] as $pick) {
                    $reserved[$pick['menu_item_id']] = ($reserved[$pick['menu_item_id']] ?? 0) + (int) ($pick['qty'] ?? 1);
                }
            });

        return $reserved;
    }

    /** Raw qty per ingredient for one portion, incl. wastage_pct. Combos with no picks use each required group's first options. */
    public function portionNeeds(int $menuItemId, ?array $comboOptionIds = null): array
    {
        $comboOptionIds ??= DB::table('combo_groups')->where('menu_item_id', $menuItemId)->where('min_select', '>', 0)->get()
            ->flatMap(fn ($g) => DB::table('combo_options')->where('combo_group_id', $g->id)->orderBy('sort_order')->orderBy('id')->limit($g->min_select)->pluck('id'))
            ->all();
        $optionItems = DB::table('combo_options')->whereIn('id', $comboOptionIds)->pluck('menu_item_id')->all();

        return DB::table('recipe_bom_lines')
            ->where(fn ($q) => $q->whereIn('menu_item_id', [$menuItemId, ...$optionItems])->orWhereIn('combo_option_id', $comboOptionIds))
            ->get()->groupBy('raw_ingredient_id')
            ->map(fn ($lines) => $lines->sum(fn ($l) => (float) $l->qty * (1 + (float) $l->wastage_pct / 100)))
            ->filter(fn ($q) => $q > 0)->all();
    }
}
