<?php

namespace App\Http\Controllers;

use App\Models\MealSubscription;
use App\Services\SubscriptionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SubscriptionController extends Controller
{
    public function __construct(private SubscriptionService $subscriptions) {}

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'menu_item_ids' => ['required', 'array', 'between:1,7'],
            'menu_item_ids.*' => ['integer'],
            'plan_days' => ['required', 'integer', 'in:15,20,30'],
            'plan_type' => ['required', 'string', 'max:32'],
            'start_date' => ['required', 'date_format:Y-m-d', 'after:today'],
        ]);
        $sub = $this->subscriptions->create($request->user(), $data['menu_item_ids'], $data['plan_days'], $data['plan_type'], $data['start_date']);

        return response()->json([
            'subscription_id' => $sub->id, 'status' => $sub->status, 'price' => number_format((float) $sub->price, 2, '.', ''), 'end_date' => $sub->end_date,
        ], 201);
    }

    public function calendar(Request $request, MealSubscription $subscription): JsonResponse
    {
        $this->own($request, $subscription);

        return response()->json([
            'status' => $subscription->status,
            'end_date' => $subscription->end_date,
            'days' => $this->subscriptions->calendar($subscription),
            'swap_options' => \Illuminate\Support\Facades\DB::table('menu_items')->where('virtual_brand_id', $subscription->virtual_brand_id)
                ->where('is_active', true)->where('is_combo', false)->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function updateDay(Request $request, MealSubscription $subscription, string $date): JsonResponse
    {
        $this->own($request, $subscription);
        $data = $request->validate([
            'action' => ['required', 'in:skip,pause,swap'],
            'menu_item_id' => ['required_if:action,swap', 'nullable', 'integer'],
        ]);
        $this->subscriptions->changeDay($subscription, $date, $data['action'], $data['menu_item_id'] ?? null);

        return response()->json(['end_date' => $subscription->refresh()->end_date]);
    }

    private function own(Request $request, MealSubscription $subscription): void
    {
        abort_unless((int) $subscription->customer_id === $request->user()->id, 404);
    }
}
