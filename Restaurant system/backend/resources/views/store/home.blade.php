@extends('layouts.store')

@section('content')
<div x-data="home" x-cloak>
    <div class="mb-4 grid grid-cols-2 gap-1 rounded-full bg-stone-200/80 p-1 dark:bg-stone-800" role="tablist">
        <button role="tab" :aria-selected="tab === 'order'" @click="tab = 'order'" :class="tab === 'order' && 'bg-white shadow-sm dark:bg-stone-950'" class="rounded-full py-2 font-medium transition">Order Now</button>
        <button role="tab" :aria-selected="tab === 'plans'" @click="tab = 'plans'" :class="tab === 'plans' && 'bg-white shadow-sm dark:bg-stone-950'" class="rounded-full py-2 font-medium transition">Meal Plans</button>
    </div>
    <p x-show="error" x-text="error" role="alert" class="note note-bad mb-3"></p>

    {{-- Order Now --}}
    <section x-show="tab === 'order'" class="space-y-3">
        <div x-show="me?.piggyback" class="note note-ok">
            <p>Add extras to your <b x-text="me?.piggyback && day(me.piggyback.date)"></b> meal-plan delivery: free delivery until <b x-text="me?.piggyback && time(me.piggyback.free_until)"></b>.</p>
            <button @click="usePiggyback" class="mt-2 font-semibold underline" x-text="$store.basket.piggyback ? 'Added to that delivery ✓' : 'Attach my basket to it'"></button>
        </div>
        <div x-show="smartPrompt" class="note note-warn">
            You ordered lunch <b x-text="me?.lunch_orders_this_week"></b> times this week. A 30-day plan saves about <b x-text="pct(30)"></b>.
            <button @click="tab = 'plans'" class="font-semibold underline">See plans</button>
        </div>

        <label class="relative block">
            <span class="sr-only">Search the menu</span>
            <svg class="pointer-events-none absolute left-3 top-1/2 h-5 w-5 -translate-y-1/2 text-stone-400" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
            <input type="search" x-model.debounce.150ms="q" placeholder="Search dishes" class="input pl-10">
        </label>

        <div class="-mx-4 flex gap-2 overflow-x-auto px-4 pb-1 [scrollbar-width:none]">
            <template x-for="b in ['All', ...brands]" :key="b">
                <button @click="brand = b" :aria-pressed="brand === b" :class="brand === b && 'chip-on'" class="chip" x-text="b"></button>
            </template>
        </div>

        <template x-if="loading">
            <div class="space-y-3" aria-hidden="true"><div class="skeleton h-24"></div><div class="skeleton h-24"></div><div class="skeleton h-24"></div></div>
        </template>
        <p x-show="!loading && !shown.length" class="py-12 text-center muted" x-text="q ? `No dishes match “${q}”.` : 'Nothing on the menu right now.'"></p>
        <template x-for="i in shown" :key="i.menu_item_id">
            <article class="card flex items-center justify-between gap-3 p-4" :class="i.sold_out && 'opacity-60'">
                <div class="min-w-0">
                    <p class="text-xs font-medium uppercase tracking-wide text-brand-600 dark:text-brand-500" x-text="i.brand"></p>
                    <h3 class="font-semibold" x-text="i.name"></h3>
                    <p class="text-sm muted">
                        <b class="text-stone-900 dark:text-stone-100" x-text="money(i.price)"></b><span x-show="i.kcal" x-text="` · ${i.kcal} kcal · ${i.protein_g ?? 0} g protein`"></span>
                    </p>
                    <span x-show="badge(i)" x-text="badge(i)" :class="i.sold_out ? 'bg-stone-200 text-stone-600 dark:bg-stone-800 dark:text-stone-300' : 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-200'" class="mt-1.5 inline-block rounded-full px-2 py-0.5 text-xs font-medium"></span>
                </div>
                <button :disabled="i.sold_out" @click="add(i)" class="btn-primary shrink-0 px-4 py-2.5" :aria-label="`${i.combo_groups.length ? 'Build' : 'Add'} ${i.name}`" x-text="i.combo_groups.length ? 'Build' : 'Add'"></button>
            </article>
        </template>
    </section>

    {{-- Combo builder sheet --}}
    <div x-show="builder" x-transition.opacity class="fixed inset-0 z-30 flex items-end bg-black/50" @click.self="builder = null" @keydown.escape.window="builder = null">
        <div x-show="builder" x-transition:enter="transition duration-200" x-transition:enter-start="translate-y-full" class="mx-auto max-h-[85vh] w-full max-w-xl overflow-y-auto rounded-t-3xl bg-white p-5 pb-[calc(1.25rem+env(safe-area-inset-bottom))] dark:bg-stone-900" role="dialog" aria-modal="true" aria-labelledby="builder-title">
            <div class="mx-auto mb-4 h-1.5 w-10 rounded-full bg-stone-300 dark:bg-stone-700" aria-hidden="true"></div>
            <template x-if="builder">
                <div class="space-y-5">
                    <div class="flex items-start justify-between gap-3">
                        <h2 id="builder-title" class="text-lg font-bold" x-text="builder.item.name"></h2>
                        <button @click="builder = null" class="-m-2 rounded-full p-2 muted hover:bg-stone-100 dark:hover:bg-stone-800" aria-label="Close">✕</button>
                    </div>
                    <template x-for="g in builder.item.combo_groups" :key="g.combo_group_id">
                        <fieldset>
                            <legend class="mb-2 font-semibold"><span x-text="g.name"></span> <span class="text-sm font-normal muted" x-text="g.min === g.max ? `pick ${g.max}` : `up to ${g.max}`"></span></legend>
                            <div class="flex flex-wrap gap-2">
                                <template x-for="o in g.options" :key="o.combo_option_id">
                                    <button type="button" :disabled="o.sold_out" @click="toggle(g, o)" :aria-pressed="picked(g, o)" :class="picked(g, o) && 'option-on'" class="option">
                                        <span x-text="o.name"></span>
                                        <span class="block text-xs muted" x-text="(+o.extra_price ? `+${money(o.extra_price)} · ` : '') + (o.kcal ?? 0) + ' kcal'"></span>
                                    </button>
                                </template>
                            </div>
                        </fieldset>
                    </template>
                    <p class="text-sm muted" aria-live="polite">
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
            <a :href="`/plans/${s.id}`" class="card flex items-center justify-between p-4 hover:ring-brand-500">
                <span><b x-text="`${s.plan_days}-day plan`"></b> <span class="block text-sm muted" x-text="`until ${day(s.end_date)}`"></span></span>
                <span class="rounded-full px-2.5 py-1 text-xs font-semibold" :class="s.status === 'active' ? 'bg-brand-50 text-brand-700 dark:bg-brand-800/40 dark:text-brand-100' : 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-200'" x-text="s.status === 'active' ? 'Active · Calendar →' : 'Awaiting payment'"></span>
            </a>
        </template>

        <div class="card space-y-5 p-5">
            <h2 class="text-lg font-bold">New meal plan</h2>
            <div class="grid grid-cols-3 gap-2">
                <template x-for="d in [15, 20, 30]" :key="d">
                    <button @click="plan.days = d" :aria-pressed="plan.days === d" :class="plan.days === d && 'option-on'" class="option py-3 text-center">
                        <b class="text-base" x-text="`${d} days`"></b><span class="block text-xs font-semibold text-brand-600 dark:text-brand-500" x-text="`save ${pct(d)}`"></span>
                    </button>
                </template>
            </div>
            <div>
                <p class="mb-2 text-sm font-medium">Rotation <span class="font-normal muted">(dishes take turns, one brand, up to 7)</span></p>
                <div class="flex flex-wrap gap-2">
                    <template x-for="i in planDishes" :key="i.menu_item_id">
                        <button @click="togglePlanDish(i)" :aria-pressed="plan.picks.includes(i.menu_item_id)" :class="plan.picks.includes(i.menu_item_id) && 'option-on'" class="option py-1.5" x-text="i.name"></button>
                    </template>
                </div>
            </div>
            <label class="block text-sm font-medium">Start date
                <input type="date" x-model="plan.start" :min="tomorrow" class="input mt-1">
            </label>
            <div class="flex items-center justify-between border-t border-stone-100 pt-4 dark:border-stone-800">
                <span x-show="plan.picks.length"><s class="text-sm text-stone-400" x-text="money(planPrice.full)"></s> <b class="text-lg" x-text="money(planPrice.total)"></b></span>
                <button :disabled="!plan.picks.length || busy" @click="createPlan" class="btn-primary ml-auto">Create plan</button>
            </div>
        </div>
    </section>

    <a x-show="tab === 'order' && $store.basket.count" x-transition href="/checkout"
       class="btn-primary fixed inset-x-4 bottom-[calc(1rem+env(safe-area-inset-bottom))] z-20 mx-auto flex max-w-xl justify-between shadow-lg shadow-brand-900/20">
        <span x-text="`${$store.basket.count} in basket · Checkout`"></span><span x-text="money($store.basket.subtotal)"></span>
    </a>
</div>
@endsection
