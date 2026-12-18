@extends('layouts.store')

@section('content')
<div x-data="home" x-cloak>
    <div class="mb-4 grid grid-cols-2 gap-1 rounded-full bg-stone-200 p-1" role="tablist">
        <button role="tab" :aria-selected="tab === 'order'" @click="tab = 'order'" :class="tab === 'order' && 'bg-white shadow'" class="rounded-full py-2 font-medium">Order Now</button>
        <button role="tab" :aria-selected="tab === 'plans'" @click="tab = 'plans'" :class="tab === 'plans' && 'bg-white shadow'" class="rounded-full py-2 font-medium">Meal Plans</button>
    </div>
    <p x-show="error" x-text="error" role="alert" class="mb-3 text-sm text-red-600"></p>

    {{-- Order Now --}}
    <section x-show="tab === 'order'" class="space-y-3">
        <div x-show="me?.piggyback" class="rounded-xl bg-green-50 p-3 text-sm text-green-900">
            <p>Add extras to your <b x-text="me?.piggyback && day(me.piggyback.date)"></b> meal-plan delivery: free delivery until <b x-text="me?.piggyback && time(me.piggyback.free_until)"></b>.</p>
            <button @click="usePiggyback" class="mt-2 font-semibold underline" x-text="$store.basket.piggyback ? 'Added to that delivery ✓' : 'Attach my basket to it'"></button>
        </div>
        <div x-show="smartPrompt" class="rounded-xl bg-amber-50 p-3 text-sm text-amber-900">
            You ordered lunch <b x-text="me?.lunch_orders_this_week"></b> times this week. A 30-day plan saves about <b x-text="pct(30)"></b>.
            <button @click="tab = 'plans'" class="font-semibold underline">See plans</button>
        </div>

        <div class="-mx-4 flex gap-2 overflow-x-auto px-4 pb-1">
            <template x-for="b in ['All', ...brands]" :key="b">
                <button @click="brand = b" :class="brand === b ? 'bg-green-700 text-white' : 'bg-white'" class="shrink-0 rounded-full border border-stone-200 px-3 py-1 text-sm" x-text="b"></button>
            </template>
        </div>

        <p x-show="!loading && !shown.length" class="py-10 text-center text-stone-500">Nothing on the menu right now.</p>
        <template x-for="i in shown" :key="i.menu_item_id">
            <article class="flex items-center justify-between gap-3 rounded-xl bg-white p-3 shadow-sm">
                <div class="min-w-0">
                    <p class="text-xs text-stone-500" x-text="i.brand"></p>
                    <h3 class="font-medium" x-text="i.name"></h3>
                    <p class="text-sm text-stone-600">
                        <span x-text="money(i.price)"></span><span x-show="i.kcal" x-text="` · ${i.kcal} kcal · ${i.protein_g ?? 0} g protein`"></span>
                    </p>
                    <span x-show="badge(i)" x-text="badge(i)" :class="i.sold_out ? 'bg-stone-200 text-stone-600' : 'bg-amber-100 text-amber-800'" class="mt-1 inline-block rounded px-2 text-xs font-medium"></span>
                </div>
                <button :disabled="i.sold_out" @click="add(i)" class="btn-primary shrink-0 px-4" x-text="i.combo_groups.length ? 'Build' : 'Add'"></button>
            </article>
        </template>
    </section>

    {{-- Combo builder sheet --}}
    <div x-show="builder" class="fixed inset-0 z-30 flex items-end bg-black/40" @click.self="builder = null" @keydown.escape.window="builder = null">
        <div class="mx-auto max-h-[85vh] w-full max-w-xl overflow-y-auto rounded-t-2xl bg-white p-4 pb-[calc(1rem+env(safe-area-inset-bottom))]" role="dialog" aria-modal="true">
            <template x-if="builder">
                <div class="space-y-4">
                    <h2 class="text-lg font-bold" x-text="builder.item.name"></h2>
                    <template x-for="g in builder.item.combo_groups" :key="g.combo_group_id">
                        <fieldset>
                            <legend class="mb-2 font-medium"><span x-text="g.name"></span> <span class="text-sm text-stone-500" x-text="g.min === g.max ? `pick ${g.max}` : `up to ${g.max}`"></span></legend>
                            <div class="flex flex-wrap gap-2">
                                <template x-for="o in g.options" :key="o.combo_option_id">
                                    <button type="button" :disabled="o.sold_out" @click="toggle(g, o)" :aria-pressed="picked(g, o)"
                                            :class="picked(g, o) ? 'border-green-700 bg-green-50' : 'border-stone-300'" class="rounded-lg border px-3 py-2 text-left text-sm disabled:opacity-40">
                                        <span x-text="o.name"></span>
                                        <span class="block text-xs text-stone-500" x-text="(+o.extra_price ? `+${money(o.extra_price)} · ` : '') + (o.kcal ?? 0) + ' kcal'"></span>
                                    </button>
                                </template>
                            </div>
                        </fieldset>
                    </template>
                    <p class="text-sm text-stone-600" aria-live="polite">
                        ≈ <b x-text="totals.kcal"></b> kcal · <b x-text="totals.protein"></b> g protein
                    </p>
                    <button :disabled="!comboOk" @click="addCombo" class="btn-primary w-full" x-text="`Add · ${money(totals.price)}`"></button>
                </div>
            </template>
        </div>
    </div>

    {{-- Meal Plans --}}
    <section x-show="tab === 'plans'" class="space-y-4">
        <template x-for="s in me?.subscriptions ?? []" :key="s.id">
            <a :href="`/plans/${s.id}`" class="flex justify-between rounded-xl bg-white p-3 shadow-sm">
                <span><b x-text="`${s.plan_days}-day plan`"></b> <span class="text-sm text-stone-500" x-text="`until ${day(s.end_date)}`"></span></span>
                <span class="text-sm" :class="s.status === 'active' ? 'text-green-700' : 'text-amber-700'" x-text="s.status === 'active' ? 'Active · Calendar' : 'Awaiting payment'"></span>
            </a>
        </template>

        <div class="space-y-4 rounded-xl bg-white p-4 shadow-sm">
            <h2 class="font-bold">New meal plan</h2>
            <div class="grid grid-cols-3 gap-2">
                <template x-for="d in [15, 20, 30]" :key="d">
                    <button @click="plan.days = d" :class="plan.days === d ? 'border-green-700 bg-green-50' : 'border-stone-300'" class="rounded-xl border p-2 text-center">
                        <b x-text="`${d} days`"></b><span class="block text-xs text-green-700" x-text="`save ${pct(d)}`"></span>
                    </button>
                </template>
            </div>
            <div>
                <p class="mb-2 text-sm font-medium">Rotation (dishes take turns, one brand)</p>
                <div class="flex flex-wrap gap-2">
                    <template x-for="i in planDishes" :key="i.menu_item_id">
                        <button @click="togglePlanDish(i)" :aria-pressed="plan.picks.includes(i.menu_item_id)"
                                :class="plan.picks.includes(i.menu_item_id) ? 'border-green-700 bg-green-50' : 'border-stone-300'"
                                class="rounded-lg border px-3 py-1.5 text-sm" x-text="i.name"></button>
                    </template>
                </div>
            </div>
            <label class="block text-sm font-medium">Start date
                <input type="date" x-model="plan.start" :min="tomorrow" class="mt-1 block w-full rounded-xl border border-stone-300 px-3 py-2">
            </label>
            <div class="flex items-center justify-between">
                <span x-show="plan.picks.length" class="text-sm"><s class="text-stone-400" x-text="money(planPrice.full)"></s> <b x-text="money(planPrice.total)"></b></span>
                <button :disabled="!plan.picks.length || busy" @click="createPlan" class="btn-primary">Create plan</button>
            </div>
        </div>
    </section>

    <a x-show="tab === 'order' && $store.basket.count" href="/checkout"
       class="btn-primary fixed inset-x-4 bottom-[calc(1rem+env(safe-area-inset-bottom))] mx-auto flex max-w-xl justify-between">
        <span x-text="`${$store.basket.count} in basket`"></span><span x-text="money($store.basket.subtotal)"></span>
    </a>
</div>
@endsection
