@extends('layouts.store')

@section('title', 'Meal plan')

@section('content')
<div x-data="plan({{ (int) $subscriptionId }})" x-cloak class="space-y-4">
    <div class="flex items-baseline justify-between">
        <h1 class="text-2xl font-bold tracking-tight">Meal plan</h1>
        <span class="text-sm muted" x-text="data ? `ends ${day(data.end_date)}` : ''"></span>
    </div>
    <p x-show="data?.status === 'pending'" class="note note-warn">Awaiting payment. The plan starts once payment is confirmed.</p>
    <p class="text-xs muted">Changes for a day close at 8:00 PM the evening before. Skipped or paused days move to the end of the plan.</p>

    <div class="flex flex-wrap gap-3 text-xs muted" aria-hidden="true">
        <span class="flex items-center gap-1"><i class="h-3 w-3 rounded bg-brand-100 ring-1 ring-brand-600"></i>Scheduled</span>
        <span class="flex items-center gap-1"><i class="h-3 w-3 rounded bg-sky-100 ring-1 ring-sky-600"></i>Swapped</span>
        <span class="flex items-center gap-1"><i class="h-3 w-3 rounded bg-stone-200 ring-1 ring-stone-400"></i>Skipped / paused / delivered</span>
    </div>

    <div x-show="!data" class="grid grid-cols-5 gap-2 sm:grid-cols-7" aria-hidden="true">
        <template x-for="n in 15"><div class="skeleton h-14 rounded-xl"></div></template>
    </div>
    <div class="grid grid-cols-5 gap-2 sm:grid-cols-7">
        <template x-for="d in data?.days ?? []" :key="d.id">
            <button @click="select(d)" :disabled="!editable(d)" :aria-label="`${day(d.date)}: ${dish(d)}, ${d.status}`" :aria-pressed="sel?.id === d.id"
                    :class="{ 'bg-brand-50 border-brand-600 dark:bg-brand-800/30': d.status === 'scheduled', 'bg-sky-50 border-sky-600 dark:bg-sky-900/30': d.status === 'swapped',
                              'bg-stone-100 border-stone-300 text-stone-400 line-through dark:bg-stone-900 dark:border-stone-700': ['skipped', 'paused'].includes(d.status),
                              'bg-stone-200 border-stone-300 dark:bg-stone-800 dark:border-stone-700': d.status === 'delivered', 'ring-2 ring-brand-600 ring-offset-1': sel?.id === d.id }"
                    class="rounded-xl border p-1.5 text-center text-xs transition disabled:opacity-60">
                <b class="block text-sm" x-text="+d.date.slice(8, 10)"></b>
                <span class="block truncate" x-text="dish(d)"></span>
            </button>
        </template>
    </div>

    <div x-show="sel" x-transition class="card sticky bottom-4 space-y-3 p-5 shadow-lg">
        <p class="font-semibold" x-text="sel ? `${day(sel.date)} · ${dish(sel)}` : ''"></p>
        <div class="grid grid-cols-2 gap-2">
            <button :disabled="busy" @click="act('skip')" class="btn-ghost">Skip</button>
            <button :disabled="busy" @click="act('pause')" class="btn-ghost">Pause</button>
        </div>
        <div class="flex gap-2">
            <select x-model.number="swapTo" class="input min-w-0 flex-1" aria-label="Swap to">
                <option value="">Swap to…</option>
                <template x-for="o in data?.swap_options ?? []" :key="o.id"><option :value="o.id" x-text="o.name"></option></template>
            </select>
            <button :disabled="busy || !swapTo" @click="act('swap')" class="btn-primary py-2.5">Swap</button>
        </div>
    </div>
    <p x-show="error" x-text="error" role="alert" class="note note-bad"></p>
</div>
@endsection
