<?php

namespace App\Http\Controllers;

use App\Models\MealSubscription;
use App\Models\Order;
use App\Services\SubscriptionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CustomerController extends Controller
{
    public function me(Request $request, SubscriptionService $subscriptions): JsonResponse
    {
        $user = $request->user();
        $subs = MealSubscription::where('customer_id', $user->id)->whereIn('status', ['pending', 'active'])
            ->get(['id', 'status', 'plan_days', 'plan_type', 'start_date', 'end_date', 'price']);

        $piggyback = DB::table('subscription_calendar')->join('meal_subscriptions', 'meal_subscriptions.id', '=', 'subscription_calendar.meal_subscription_id')
            ->where('meal_subscriptions.customer_id', $user->id)->where('meal_subscriptions.status', 'active')
            ->whereIn('subscription_calendar.status', ['scheduled', 'swapped'])->where('subscription_calendar.date', '>=', today()->toDateString())
            ->orderBy('subscription_calendar.date')->limit(3)->get(['subscription_calendar.id', 'subscription_calendar.date'])
            ->first(fn ($row) => now()->lt($subscriptions->cutoff($row->date)));

        $lunches = Order::where('customer_id', $user->id)->where('created_at', '>=', now()->startOfWeek())
            ->whereNotIn('status', ['cancelled', 'voided'])->get(['created_at'])
            ->filter(fn (Order $o) => $o->created_at->hour >= 11 && $o->created_at->hour < 15)->count();

        return response()->json([
            'user' => ['id' => $user->id, 'name' => $user->name, 'phone' => $user->phone],
            'subscriptions' => $subs,
            'piggyback' => $piggyback ? [
                'subscription_calendar_id' => $piggyback->id, 'date' => $piggyback->date,
                'free_until' => $subscriptions->cutoff($piggyback->date)->toIso8601String(),
            ] : null,
            'lunch_orders_this_week' => $lunches,
            'plan_discounts' => config('system.plan_discounts'),
        ]);
    }

    public function orders(Request $request): JsonResponse
    {
        return response()->json(['orders' => Order::where('customer_id', $request->user()->id)->latest('id')->limit(10)
            ->get(['id', 'status', 'total', 'label', 'created_at'])]);
    }

    public function subscribePush(Request $request): JsonResponse
    {
        $data = $request->validate([
            'endpoint' => ['required', 'url:https', 'max:500'],
            'keys.p256dh' => ['required', 'string', 'max:255'],
            'keys.auth' => ['required', 'string', 'max:255'],
        ]);
        DB::table('push_subscriptions')->upsert([[
            'user_id' => $request->user()->id, 'endpoint' => $data['endpoint'], 'p256dh' => $data['keys']['p256dh'],
            'auth' => $data['keys']['auth'], 'created_at' => now(), 'updated_at' => now(),
        ]], ['endpoint'], ['user_id', 'p256dh', 'auth', 'updated_at']);

        return response()->json(status: 204);
    }
}
