@extends('layouts.store')

@section('title', 'Track order')

@section('content')
<div x-data="tracker({{ (int) $orderId }})" x-cloak class="space-y-4">
    <div class="flex items-baseline justify-between">
        <h1 class="text-xl font-bold" x-text="`Order #${id}`"></h1>
        <span x-show="t?.eta_minutes !== null && t?.eta_minutes !== undefined" class="text-sm text-stone-600" x-text="`~${t?.eta_minutes} min`"></span>
    </div>
    <p x-show="t?.label" x-text="t?.label" class="text-sm font-semibold text-amber-700"></p>

    <ol class="space-y-2 rounded-xl bg-white p-4 shadow-sm" aria-live="polite">
        <template x-for="[key, label] in steps" :key="key">
            <li class="flex items-center gap-3">
                <span :class="t?.timeline?.[key] ? 'bg-green-700' : 'bg-stone-300'" class="h-3 w-3 shrink-0 rounded-full"></span>
                <span :class="t?.timeline?.[key] ? 'font-medium' : 'text-stone-400'" x-text="label"></span>
                <span class="ml-auto text-xs text-stone-500" x-text="t?.timeline?.[key] ? time(t.timeline[key]) : ''"></span>
            </li>
        </template>
        <li x-show="['cancelled', 'voided'].includes(t?.status)" class="font-medium text-red-700">This order was cancelled.</li>
        <li x-show="t?.status === 'pending_approval'" class="text-sm text-stone-600">Waiting for the restaurant to confirm.</li>
    </ol>

    <div x-show="t?.status === 'out_for_delivery'" class="space-y-2">
        <div x-ref="map" class="h-72 overflow-hidden rounded-xl bg-stone-200" role="img" aria-label="Rider location map"></div>
        <p class="rounded-xl bg-white p-3 text-center shadow-sm">Give the rider this code: <b class="font-mono text-2xl tracking-widest" x-text="t?.delivery_otp"></b></p>
    </div>

    <button x-show="canNotify" @click="notify" class="w-full rounded-xl border border-green-700 py-2 font-medium text-green-700">Notify me about this order</button>
    <p x-show="error" x-text="error" role="alert" class="text-sm text-red-600"></p>
</div>
@endsection
