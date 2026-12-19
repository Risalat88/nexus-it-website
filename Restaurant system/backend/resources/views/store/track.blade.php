@extends('layouts.store')

@section('title', 'Track order')

@section('content')
<div x-data="tracker({{ (int) $orderId }})" x-cloak class="space-y-4">
    <div class="flex items-baseline justify-between">
        <h1 class="text-2xl font-bold tracking-tight" x-text="`Order #${id}`"></h1>
        <span x-show="t?.eta_minutes !== null && t?.eta_minutes !== undefined" class="rounded-full bg-brand-50 px-3 py-1 text-sm font-semibold text-brand-700 dark:bg-brand-800/40 dark:text-brand-100" x-text="`~${t?.eta_minutes} min`"></span>
    </div>
    <p x-show="t?.label" x-text="t?.label" class="note note-warn font-semibold"></p>

    <div x-show="!t && !error" class="skeleton h-56" aria-hidden="true"></div>
    <ol x-show="t" class="card p-5" aria-live="polite">
        <template x-for="([key, label], n) in steps" :key="key">
            <li class="relative flex gap-4 pb-5 last:pb-0">
                <span x-show="n < steps.length - 1" class="absolute left-[11px] top-6 h-full w-0.5" :class="t?.timeline?.[steps[n + 1][0]] ? 'bg-brand-600' : 'bg-stone-200 dark:bg-stone-800'" aria-hidden="true"></span>
                <span :class="t?.timeline?.[key] ? 'bg-brand-600 text-white' : 'border-2 border-stone-300 bg-white dark:border-stone-700 dark:bg-stone-900'" class="relative grid h-6 w-6 shrink-0 place-items-center rounded-full text-xs" x-text="t?.timeline?.[key] ? '✓' : ''"></span>
                <span :class="t?.timeline?.[key] ? 'font-semibold' : 'text-stone-400'" x-text="label"></span>
                <span class="ml-auto text-xs muted" x-text="t?.timeline?.[key] ? time(t.timeline[key]) : ''"></span>
            </li>
        </template>
        <li x-show="['cancelled', 'voided'].includes(t?.status)" class="note note-bad mt-4">This order was cancelled.</li>
        <li x-show="t?.status === 'pending_approval'" class="mt-4 text-sm muted">Waiting for the restaurant to confirm.</li>
    </ol>

    <div x-show="t?.status === 'out_for_delivery'" class="space-y-3">
        <div x-ref="map" class="card h-72 overflow-hidden" role="img" aria-label="Rider location map"></div>
        <div class="card p-4 text-center">
            <p class="text-sm muted">Give the rider this code</p>
            <b class="font-mono text-3xl tracking-[0.3em]" x-text="t?.delivery_otp"></b>
        </div>
    </div>

    <button x-show="canNotify" @click="notify" class="btn-ghost w-full border-brand-600 text-brand-700 dark:text-brand-500">🔔 Notify me about this order</button>
    <p x-show="error" x-text="error" role="alert" class="note note-bad"></p>
</div>
@endsection
