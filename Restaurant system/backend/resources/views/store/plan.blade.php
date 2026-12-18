@extends('layouts.store')

@section('title', 'Meal plan')

@section('content')
<div x-data="plan({{ (int) $subscriptionId }})" x-cloak class="space-y-4">
    <div class="flex items-baseline justify-between">
        <h1 class="text-xl font-bold">Meal plan calendar</h1>
        <span class="text-sm text-stone-600" x-text="data ? `ends ${day(data.end_date)}` : ''"></span>
    </div>
    <p x-show="data?.status === 'pending'" class="rounded-xl bg-amber-50 p-3 text-sm text-amber-900">Awaiting payment. The plan starts once payment is confirmed.</p>
    <p class="text-xs text-stone-500">Changes for a day close at 8:00 PM the evening before. Skipped or paused days move to the end of the plan.</p>

    <div class="grid grid-cols-5 gap-2 sm:grid-cols-7">
        <template x-for="d in data?.days ?? []" :key="d.id">
            <button @click="select(d)" :disabled="!editable(d)" :aria-label="`${day(d.date)}: ${d.status}`"
                    :class="{ 'bg-green-50 border-green-600': d.status === 'scheduled', 'bg-sky-50 border-sky-600': d.status === 'swapped',
                              'bg-stone-100 border-stone-300 text-stone-400 line-through': ['skipped', 'paused'].includes(d.status),
                              'bg-stone-200 border-stone-300': d.status === 'delivered', 'ring-2 ring-green-700': sel?.id === d.id }"
                    class="rounded-lg border p-1.5 text-center text-xs disabled:opacity-60">
                <b class="block text-sm" x-text="+d.date.slice(8, 10)"></b>
                <span class="block truncate" x-text="dish(d)"></span>
            </button>
        </template>
    </div>

    <div x-show="sel" class="space-y-3 rounded-xl bg-white p-4 shadow-sm">
        <p class="font-medium" x-text="sel ? `${day(sel.date)} · ${dish(sel)}` : ''"></p>
        <div class="grid grid-cols-2 gap-2">
            <button :disabled="busy" @click="act('skip')" class="rounded-xl border border-stone-300 py-2">Skip</button>
            <button :disabled="busy" @click="act('pause')" class="rounded-xl border border-stone-300 py-2">Pause</button>
        </div>
        <div class="flex gap-2">
            <select x-model.number="swapTo" class="min-w-0 flex-1 rounded-xl border border-stone-300 px-3 py-2" aria-label="Swap to">
                <option value="">Swap to…</option>
                <template x-for="o in data?.swap_options ?? []" :key="o.id"><option :value="o.id" x-text="o.name"></option></template>
            </select>
            <button :disabled="busy || !swapTo" @click="act('swap')" class="btn-primary">Swap</button>
        </div>
    </div>
    <p x-show="error" x-text="error" role="alert" class="text-sm text-red-600"></p>
</div>
@endsection
