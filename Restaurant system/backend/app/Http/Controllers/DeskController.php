<?php

namespace App\Http\Controllers;

use App\Models\JournalEntry;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use App\Services\OrderService;
use App\Services\RestaurantLedgerService;
use DomainException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/** Restaurant ops: the Client PC (hybrid) or the Manager/Kitchen phone apps (mobile_only). Delta sync, merge writes, dine-in, journal, reports. */
class DeskController extends Controller
{
    public const STAFF = ['cashier', 'kitchen', 'manager', 'owner'];

    private const PAGE = 500;

    private const ACTIVE = ['pending_payment', 'pending_approval', 'accepted', 'preparing', 'ready_for_pickup', 'out_for_delivery'];

    /** Settings the PC may edit offline and merge field by field. Nothing here moves money or stock. */
    private const EDITABLE = [
        'delivery_zones' => [
            'sla_minutes' => ['integer', 'between:5,240'], 'peak_buffer_min' => ['integer', 'between:0,120'],
            'base_fee' => ['numeric', 'between:0,100000'], 'on_time_bonus' => ['numeric', 'between:0,100000'],
            'late_base_fee' => ['numeric', 'between:0,100000'], 'is_active' => ['boolean'],
        ],
        'raw_ingredients' => ['low_stock_threshold' => ['numeric', 'min:0']],
        'mfs_personal_sims' => ['monthly_cap' => ['numeric', 'min:0'], 'is_active' => ['boolean']],
        'menu_items' => ['station' => ['in:grill,wok,beverage,packing']],
    ];

    public function login(Request $request): JsonResponse
    {
        abort_unless(config('system.setup_type') === 'hybrid', 404);
        $user = AuthController::staff($request, self::STAFF);
        if ($user instanceof JsonResponse) {
            return $user;
        }
        $abilities = in_array($user->role, ['manager', 'owner'], true) ? ['desk', 'trxid:approve'] : ['desk'];

        return response()->json([
            'token' => $user->createToken('client-pc:'.($request->input('device') ?? 'pc'), $abilities, now()->addDays(AuthController::STAFF_TOKEN_DAYS))->plainTextToken,
            'user' => ['id' => $user->id, 'name' => $user->name, 'role' => $user->role],
        ]);
    }

    /** Rows changed since the cursor; the response's cursor is the server time the query started. */
    public function sync(Request $request): JsonResponse
    {
        $data = $request->validate(['since' => ['nullable', 'date'], 'unprinted' => ['nullable', 'integer', 'min:0'], 'printer_error' => ['nullable', 'string']]);
        $since = $data['since'] ?? null;
        if (isset($data['unprinted'])) {
            // The PC's print-queue health, for the Developer Diagnostics PC topology.
            DB::table('system_status')->upsert([[
                'key' => 'pc_printer:'.Str::limit(Str::after($request->user()->currentAccessToken()->name ?? '', 'client-pc:'), 40, ''),
                'value' => json_encode(['unprinted' => (int) $data['unprinted'], 'error' => Str::limit($data['printer_error'] ?? '', 120, '')]),
                'updated_at' => now(),
            ]], ['key'], ['value', 'updated_at']);
        }
        $cursor = now();
        $managing = in_array($request->user()->role, ['manager', 'owner'], true);
        $changed = fn ($q, string $col = 'updated_at') => $since ? $q->where($col, '>=', Carbon::parse($since)) : $q;

        $orders = $changed(Order::query()->where(fn ($q) => $q->whereIn('status', self::ACTIVE)->orWhere('updated_at', '>=', today())), 'orders.updated_at')
            ->orderBy('updated_at')->orderBy('id')->limit(self::PAGE)->get();
        if ($orders->count() === self::PAGE) {
            // A full page: resume from the last row sent (the cursor is inclusive) instead of skipping the rest.
            $cursor = Carbon::parse($orders->last()->updated_at);
        }
        $items = DB::table('order_items')->join('menu_items', 'menu_items.id', '=', 'order_items.menu_item_id')
            ->whereIn('order_items.order_id', $orders->pluck('id'))->get(['order_items.order_id', 'order_items.menu_item_id', 'menu_items.name', 'order_items.qty', 'order_items.line_total', 'order_items.options_json'])
            ->groupBy('order_id');
        $payments = $managing ? Payment::whereIn('order_id', $orders->pluck('id'))->whereIn('status', ['pending', 'auto_matched', 'approved'])
            ->with('sim:id,number')->get()->keyBy('order_id') : collect();

        $tables = [
            'orders' => $orders->map(fn (Order $o) => [
                'id' => $o->id, 'status' => $o->status, 'mode' => $o->mode, 'label' => $o->label, 'client_ref' => $o->client_ref,
                'payment_method' => $o->payment_method, 'total' => $o->total, 'delivery_zone_id' => $o->delivery_zone_id,
                'rider_profile_id' => $o->rider_profile_id, 'sla_minutes' => $o->sla_minutes,
                ...collect(['created_at', 'accepted_at', 'kot_requested_at', 'ready_at', 'picked_up_at', 'updated_at'])
                    ->mapWithKeys(fn ($k) => [$k => $o->{$k} ? Carbon::parse($o->{$k})->toIso8601String() : null]),
                'items' => ($items[$o->id] ?? collect())->map(fn ($i) => [
                    'menu_item_id' => $i->menu_item_id, 'name' => $i->name, 'qty' => $i->qty, 'line_total' => $i->line_total,
                    'combo_option_ids' => json_decode($i->options_json ?? 'null', true)['combo_option_ids'] ?? [],
                ])->values(),
                'payment' => ($p = $payments[$o->id] ?? null) ? [
                    'method' => $p->method, 'mode' => $p->mode, 'status' => $p->status, 'amount' => $p->amount, 'received_amount' => $p->received_amount,
                    'trx_id' => $p->trx_id, 'sender_last4' => $p->sender_last4, 'sim_number' => $p->sim?->number,
                ] : null,
            ])->values(),
            'menu_items' => $changed(DB::table('menu_items'))->get(['id', 'virtual_brand_id', 'name', 'price', 'is_combo', 'is_active', 'is_sold_out', 'station', 'updated_at']),
            'brands' => $changed(DB::table('virtual_brands'))->get(['id', 'name', 'is_active', 'updated_at']),
            'daily_quotas' => $changed(DB::table('daily_quotas')->where('date', today()->toDateString()))
                ->get(['id', 'menu_item_id', 'total_qty', 'subscription_reserved_qty', 'on_demand_qty', 'soft_locked_qty', 'updated_at']),
            'raw_ingredients' => $changed(DB::table('raw_ingredients'))
                ->get(array_merge(['id', 'name', 'unit', 'current_qty', 'low_stock_threshold', 'updated_at'], $managing ? ['avg_cost'] : [])),
            'stock_alarms' => $changed(DB::table('stock_alarms')->leftJoin('raw_ingredients', 'raw_ingredients.id', '=', 'stock_alarms.raw_ingredient_id')
                ->leftJoin('daily_quotas', 'daily_quotas.id', '=', 'stock_alarms.daily_quota_id')->leftJoin('menu_items', 'menu_items.id', '=', 'daily_quotas.menu_item_id'), 'stock_alarms.updated_at')
                ->where(fn ($q) => $q->where('stock_alarms.status', '!=', 'resolved')->orWhere('stock_alarms.updated_at', '>=', today()))
                ->get(['stock_alarms.id', 'stock_alarms.tier', 'stock_alarms.status', 'stock_alarms.triggered_at', 'stock_alarms.updated_at',
                    'raw_ingredients.name AS ingredient', 'raw_ingredients.current_qty', 'raw_ingredients.unit', 'menu_items.name AS dish']),
        ];
        if ($managing) {
            $tables['delivery_zones'] = $changed(DB::table('delivery_zones'))->get(['id', 'name', 'radius_km', ...array_keys(self::EDITABLE['delivery_zones']), 'updated_at']);
            $month = now()->format('Y-m');
            $tables['mfs_personal_sims'] = $changed(DB::table('mfs_personal_sims'))->get(['id', 'provider', 'number', 'monthly_cap', 'month_used', 'usage_month', 'is_active', 'updated_at'])
                ->map(fn ($s) => tap($s, fn ($s) => $s->month_used = $s->usage_month === $month ? $s->month_used : '0.00'));
            // Always whole (a few rows): COD in hand moves with orders, not with the profile row. Read-only cash-up view.
            $tables['riders'] = DB::table('rider_profiles')->join('users', 'users.id', '=', 'rider_profiles.user_id')
                ->get(['rider_profiles.id', 'users.name', 'users.phone', 'rider_profiles.kyc_status', 'rider_profiles.is_online', 'rider_profiles.tier',
                    'rider_profiles.cod_deposit_balance', 'rider_profiles.cod_cap',
                    DB::raw("(SELECT COALESCE(SUM(total), 0) FROM orders WHERE orders.rider_profile_id = rider_profiles.id AND orders.payment_method = 'cod'
                        AND orders.status IN ('accepted', 'preparing', 'ready_for_pickup', 'out_for_delivery', 'delivered') AND orders.updated_at >= '".today()->toDateTimeString()."') AS cod_today")]);
            $tables['stock_wastage_logs'] = $changed(DB::table('stock_wastage_logs')->join('raw_ingredients', 'raw_ingredients.id', '=', 'stock_wastage_logs.raw_ingredient_id')
                ->where('logged_at', '>=', now()->subDays(7)), 'stock_wastage_logs.updated_at')
                ->get(['stock_wastage_logs.id', 'raw_ingredients.name AS ingredient', 'raw_ingredients.unit', 'stock_wastage_logs.qty', 'stock_wastage_logs.cost', 'stock_wastage_logs.reason', 'stock_wastage_logs.logged_at', 'stock_wastage_logs.updated_at']);
        }

        return response()->json(['cursor' => $cursor->toIso8601String(), 'tables' => $tables]);
    }

    /**
     * Field-level compare-and-set for the PC's 3-way merge: each change carries the value the PC started from (base).
     * A field is written only if the server still holds that base; otherwise it is returned as a conflict and the server value stands.
     */
    public function update(Request $request, string $table, int $id): JsonResponse
    {
        $fields = self::EDITABLE[$table] ?? abort(404);
        $changes = $request->validate(['changes' => ['required', 'array', 'min:1']])['changes'];
        if ($unknown = array_diff(array_keys($changes), array_keys($fields))) {
            return response()->json(['message' => 'Not editable: '.implode(', ', $unknown)], 422);
        }
        $request->validate(collect($changes)->flatMap(fn ($c, $f) => ["changes.$f.base" => ['present'], "changes.$f.value" => ['required', ...$fields[$f]]])->all());

        return DB::transaction(function () use ($table, $id, $changes, $fields) {
            $row = (array) (DB::table($table)->where('id', $id)->lockForUpdate()->first() ?? abort(404));
            $apply = $conflicts = [];
            foreach ($changes as $field => $c) {
                if ($this->same($row[$field], $c['value'])) {
                    continue;
                }
                if ($this->same($row[$field], $c['base'])) {
                    $apply[$field] = $c['value'];
                } else {
                    $conflicts[] = ['field' => $field, 'base' => $c['base'], 'mine' => $c['value'], 'theirs' => $row[$field]];
                }
            }
            if ($apply) {
                DB::table($table)->where('id', $id)->update($apply + ['updated_at' => now()]);
            }

            return response()->json(['row' => DB::table($table)->where('id', $id)->first(['id', ...array_keys($fields), 'updated_at']), 'conflicts' => $conflicts]);
        });
    }

    public function dineIn(Request $request, OrderService $orders): JsonResponse
    {
        $data = $request->validate([
            'client_ref' => ['required', 'uuid'],
            'table' => ['required', 'string', 'max:20'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.menu_item_id' => ['required', 'integer'],
            'items.*.qty' => ['required', 'integer', 'between:1,50'],
            'items.*.combo_option_ids' => ['nullable', 'array'],
            'items.*.combo_option_ids.*' => ['integer'],
        ]);
        // A retried upload from the PC's outbox returns the order it already made.
        $order = Order::where('client_ref', $data['client_ref'])->first();
        $created = ! $order;
        try {
            $order ??= $orders->placeDineIn($data);
        } catch (UniqueConstraintViolationException) {
            [$order, $created] = [Order::where('client_ref', $data['client_ref'])->firstOrFail(), false]; // a parallel retry won
        }

        return response()->json(['order_id' => $order->id, 'client_ref' => $order->client_ref, 'status' => $order->status, 'total' => $order->total], $created ? 201 : 200);
    }

    public function settle(Request $request, OrderService $orders): JsonResponse
    {
        $refs = $request->validate(['client_refs' => ['required', 'array', 'min:1', 'max:20'], 'client_refs.*' => ['uuid']])['client_refs'];
        $found = Order::whereIn('client_ref', $refs)->get();
        if ($found->count() !== count(array_unique($refs))) {
            return response()->json(['message' => 'Some table orders have not reached the server yet.'], 409);
        }

        return response()->json(['orders' => $found->map(fn (Order $o) => ['order_id' => $o->id, 'status' => $orders->settleDineIn($o, $request->user())->status, 'total' => $o->total])]);
    }

    public function ackAlarm(Request $request, int $alarm): JsonResponse
    {
        $done = DB::table('stock_alarms')->where('id', $alarm)->where('status', 'open')
            ->update(['status' => 'acknowledged', 'acknowledged_by' => $request->user()->id, 'updated_at' => now()]);

        return response()->json(['acknowledged' => (bool) $done]);
    }

    public function journal(Request $request): JsonResponse
    {
        [$from, $to] = $this->period($request, now()->subDays(6));
        $entries = JournalEntry::with('lines')->whereBetween('posted_at', [$from, $to])->orderByDesc('id')->limit(300)->get();
        $reversed = JournalEntry::whereIn('reverses_entry_id', $entries->pluck('id'))->pluck('reverses_entry_id')->flip();

        return response()->json(['entries' => $entries->map(fn (JournalEntry $e) => [
            'id' => $e->id, 'posted_at' => Carbon::parse($e->posted_at)->toIso8601String(), 'event' => $e->event, 'memo' => $e->memo,
            'brand_id' => $e->cost_center_brand_id, 'reverses_entry_id' => $e->reverses_entry_id, 'reversed' => isset($reversed[$e->id]), 'void_reason' => $e->void_reason,
            'lines' => $e->lines->map(fn ($l) => ['account' => $l->account_code, 'debit' => $l->debit, 'credit' => $l->credit, 'brand_id' => $l->cost_center_brand_id]),
        ])]);
    }

    /** Void = reversing entry approved by a different manager's PIN; a paid order goes to voided with its payment refunded. */
    public function reverse(Request $request, JournalEntry $entry, RestaurantLedgerService $ledger, OrderService $orders): JsonResponse
    {
        $data = $request->validate(['pin' => ['required', 'string', 'min:4', 'max:8'], 'reason' => ['required', 'string', 'max:255']]);
        if (JournalEntry::where('reverses_entry_id', $entry->id)->exists()) {
            throw new DomainException('This entry is already reversed.');
        }

        // Manager PINs are short: 5 refused voids per requester lock voids for 15 minutes.
        $pinKey = 'void-pin:'.$request->user()->id;
        if (RateLimiter::tooManyAttempts($pinKey, 5)) {
            return response()->json(['message' => 'Too many refused voids. Try again in 15 minutes.'], 429);
        }

        try {
            $reversal = $this->reverseInTransaction($entry, $data, $ledger, $orders);
        } catch (DomainException $e) {
            RateLimiter::hit($pinKey, 900);
            throw $e;
        }
        RateLimiter::clear($pinKey);

        return response()->json(['id' => $reversal->id, 'reverses_entry_id' => $entry->id], 201);
    }

    private function reverseInTransaction(JournalEntry $entry, array $data, RestaurantLedgerService $ledger, OrderService $orders): JournalEntry
    {
        return DB::transaction(function () use ($entry, $data, $ledger, $orders) {
            $reversal = $ledger->reverseJournalWithApproval($entry, $data['pin'], $data['reason']);
            $payment = $entry->event === 'order_paid' && $entry->source_type === (new Payment)->getMorphClass() ? Payment::find($entry->source_id) : null;
            if ($payment) {
                $payment->forceFill(['status' => 'refunded'])->save();
                $order = Order::whereKey($payment->order_id)->lockForUpdate()->first();
                if ($order && in_array('voided', OrderService::FLOW[$order->status] ?? [], true)) {
                    $orders->transition($order, 'voided');
                }
            }

            return $reversal;
        });
    }

    /** Income and expense accounts for the period, split by brand cost center, plus the hash-chain check. */
    public function pnl(Request $request, RestaurantLedgerService $ledger): JsonResponse
    {
        [$from, $to] = $this->period($request, now()->startOfMonth());
        $rows = DB::table('journal_lines')->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->join('accounts', 'accounts.code', '=', 'journal_lines.account_code')
            ->whereIn('accounts.type', ['income', 'expense'])->whereBetween('journal_entries.posted_at', [$from, $to])
            ->groupBy('accounts.code', 'accounts.name', 'accounts.type', 'journal_lines.cost_center_brand_id')
            ->selectRaw('accounts.code, accounts.name, accounts.type, journal_lines.cost_center_brand_id AS brand_id, SUM(journal_lines.debit) AS debit, SUM(journal_lines.credit) AS credit')
            ->get()->map(fn ($r) => [
                'code' => $r->code, 'name' => $r->name, 'type' => $r->type, 'brand_id' => $r->brand_id === null ? null : (int) $r->brand_id,
                'amount' => round($r->type === 'income' ? $r->credit - $r->debit : $r->debit - $r->credit, 2),
            ]);
        $sum = fn ($rows, $type) => round($rows->where('type', $type)->sum('amount'), 2);
        $brands = DB::table('virtual_brands')->pluck('name', 'id');

        return response()->json([
            'from' => $from->toDateString(), 'to' => $to->toDateString(),
            'accounts' => $rows->values(),
            'by_brand' => $rows->groupBy(fn ($r) => $r['brand_id'] ?? 0)->map(fn ($g, $id) => [
                'brand_id' => $id ?: null, 'name' => $brands[$id] ?? 'Shared', 'income' => $sum($g, 'income'), 'expense' => $sum($g, 'expense'),
                'net' => round($sum($g, 'income') - $sum($g, 'expense'), 2),
            ])->values(),
            'totals' => ['income' => $sum($rows, 'income'), 'expense' => $sum($rows, 'expense'), 'net' => round($sum($rows, 'income') - $sum($rows, 'expense'), 2)],
            'chain_ok' => $ledger->verifyChain(),
        ]);
    }

    /** @return array{0: Carbon, 1: Carbon} */
    private function period(Request $request, Carbon $defaultFrom): array
    {
        $data = $request->validate(['from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from']]);

        return [isset($data['from']) ? Carbon::parse($data['from'])->startOfDay() : $defaultFrom->startOfDay(), isset($data['to']) ? Carbon::parse($data['to'])->endOfDay() : now()->endOfDay()];
    }

    private function same(mixed $a, mixed $b): bool
    {
        if (is_bool($a) || is_bool($b)) {
            return (bool) $a === (bool) $b;
        }

        return is_numeric($a) && is_numeric($b) ? abs((float) $a - (float) $b) < 0.0005 : (string) $a === (string) $b;
    }
}
