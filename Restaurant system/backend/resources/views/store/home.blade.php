@extends('layouts.store')

@section('content')
<div x-data="home" x-cloak>
    <div class="rise mb-6">
        <h1 class="text-[2.75rem] font-extrabold leading-[.92]">What are you<br>hungry for<span class="text-brand-600">?</span></h1>
        <p x-show="items.length" class="mt-3 flex items-center gap-2 text-sm muted"><span class="live-dot" aria-hidden="true"></span><span x-text="`${items.filter((i) => !i.sold_out).length} dishes cooking today`"></span></p>
    </div>
    <div class="relative mb-5 grid grid-cols-2 rounded-full bg-ink/[.06] p-1 dark:bg-white/[.07]" role="tablist">
        <span class="absolute inset-y-1 left-1 w-[calc(50%-.25rem)] rounded-full bg-white shadow-sm transition-transform duration-500 dark:bg-ink-soft"
              style="transition-timing-function: var(--ease-spring)" :style="tab === 'plans' && 'transform: translateX(100%)'" aria-hidden="true"></span>
        <button role="tab" :aria-selected="tab === 'order'" @click="tab = 'order'" class="relative py-2.5 font-semibold transition" :class="tab !== 'order' && 'muted'">Order now</button>
        <button role="tab" :aria-selected="tab === 'plans'" @click="tab = 'plans'" class="relative py-2.5 font-semibold transition" :class="tab !== 'plans' && 'muted'">Meal plans</button>
    </div>
    <p x-show="error" x-text="error" role="alert" class="note note-bad mb-3"></p>

    {{-- Order Now --}}
    <section x-show="tab === 'order'" class="rise space-y-3">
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

        <div class="-mx-4 flex gap-1 overflow-x-auto px-4 pb-1 [scrollbar-width:none]">
            <template x-for="b in ['All', ...brands]" :key="b">
                <button @click="brand = b" :aria-pressed="brand === b" :class="brand === b && 'chip-on'" class="chip" x-text="b"></button>
            </template>
        </div>

        <template x-if="loading">
            <div class="space-y-3 pt-2" aria-hidden="true"><div class="skeleton h-20"></div><div class="skeleton h-20"></div><div class="skeleton h-20"></div></div>
        </template>
        <p x-show="!loading && !shown.length" class="py-12 text-center muted" x-text="q ? `No dishes match “${q}”.` : 'Nothing on the menu right now.'"></p>
        <div>
            <template x-for="(i, n) in shown" :key="i.menu_item_id">
                <article class="rise flex items-center gap-4 border-b border-ink/10 py-4 last:border-0 dark:border-white/10" :style="`--i:${n}`">
                    <div class="min-w-0 flex-1" :class="i.sold_out && 'opacity-45'">
                        <h3 class="text-[1.22rem] font-bold leading-tight" x-text="i.name"></h3>
                        <p class="mt-1 text-sm muted"><span x-text="i.brand"></span><span x-show="i.kcal" x-text="` · ${i.kcal} kcal · ${i.protein_g ?? 0} g protein`"></span></p>
                        <p x-show="badge(i)" class="mt-1 text-sm font-semibold" :class="i.sold_out ? 'muted' : 'text-brand-600 dark:text-brand-500'" x-text="badge(i)"></p>
                    </div>
                    <div class="flex shrink-0 flex-col items-end gap-2">
                        <b class="display num text-lg font-bold" :class="i.sold_out && 'opacity-45'" x-text="money(i.price)"></b>
                        <template x-if="i.combo_groups.length">
                            <button :disabled="i.sold_out || $store.shop.paused" @click="add(i)" class="btn-ghost px-4 py-1.5 text-sm" :aria-label="`Build ${i.name}`">Build</button>
                        </template>
                        <template x-if="!i.combo_groups.length && !qty(i)">
                            <button :disabled="i.sold_out || $store.shop.paused" @click="add(i)" class="btn-primary btn-ember h-10 w-10 p-0 text-xl leading-none" :aria-label="`Add ${i.name}`">+</button>
                        </template>
                        <template x-if="!i.combo_groups.length && qty(i)">
                            <div class="flex animate-pop items-center rounded-full bg-ink text-paper dark:bg-paper dark:text-ink">
                                <button @click="$store.basket.change(`${i.menu_item_id}`, -1)" class="h-10 w-10 text-lg" :aria-label="`One less ${i.name}`">−</button>
                                <span class="num min-w-5 text-center font-bold" x-text="qty(i)" aria-live="polite"></span>
                                <button :disabled="qty(i) >= i.remaining_qty || $store.shop.paused" @click="add(i)" class="h-10 w-10 text-lg disabled:opacity-40" :aria-label="`One more ${i.name}`">+</button>
                            </div>
                        </template>
                    </div>
                </article>
            </template>
        </div>
    </section>

    {{-- Combo builder sheet --}}
    <div x-show="builder" x-transition.opacity class="fixed inset-0 z-30 flex items-end bg-ink/50 backdrop-blur-[2px]" @click.self="builder = null" @keydown.escape.window="builder = null">
        <div x-show="builder" class="animate-sheet mx-auto max-h-[85vh] w-full max-w-xl overflow-y-auto rounded-t-[2rem] bg-paper p-5 pb-[calc(1.25rem+env(safe-area-inset-bottom))] dark:bg-ink-soft" role="dialog" aria-modal="true" aria-labelledby="builder-title">
            <div class="mx-auto mb-4 h-1.5 w-10 rounded-full bg-stone-300 dark:bg-stone-700" aria-hidden="true"></div>
            <template x-if="builder">
                <div class="space-y-5">
                    <div class="flex items-start justify-between gap-3">
                        <h2 id="builder-title" class="text-2xl font-extrabold" x-text="builder.item.name"></h2>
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
                    <button :disabled="!comboOk || $store.shop.paused" @click="addCombo" class="btn-primary w-full" x-text="`Add · ${money(totals.price)}`"></button>
                </div>
            </template>
        </div>
    </div>

    {{-- Meal Plans --}}
    <section x-show="tab === 'plans'" class="rise space-y-4">
        <template x-for="s in me?.subscriptions ?? []" :key="s.id">
            <a :href="`/plans/${s.id}`" class="card flex items-center justify-between p-4 hover:ring-brand-500">
                <span><b x-text="`${s.plan_days}-day plan`"></b> <span class="block text-sm muted" x-text="`until ${day(s.end_date)}`"></span></span>
                <span class="rounded-full px-2.5 py-1 text-xs font-semibold" :class="s.status === 'active' ? 'bg-brand-50 text-brand-700 dark:bg-brand-800/40 dark:text-brand-100' : 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-200'" x-text="s.status === 'active' ? 'Active · Calendar →' : 'Awaiting payment'"></span>
            </a>
        </template>

        <div class="card space-y-5 p-5">
            <h2 class="text-2xl font-extrabold">New meal plan</h2>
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
                <button :disabled="!plan.picks.length || busy || $store.shop.paused" @click="createPlan" class="btn-primary ml-auto">Create plan</button>
            </div>
        </div>
    </section>

    <a x-show="tab === 'order' && $store.basket.count" href="/checkout"
       x-transition:enter="transition duration-500" x-transition:enter-start="translate-y-[150%]" x-transition:leave="transition duration-200" x-transition:leave-end="translate-y-[150%]"
       style="transition-timing-function: var(--ease-spring)"
       class="fixed inset-x-4 bottom-[calc(1rem+env(safe-area-inset-bottom))] z-20 mx-auto flex max-w-xl items-center gap-3 rounded-full bg-ink py-2 pl-2 pr-5 text-paper shadow-2xl shadow-ink/30 transition-colors hover:bg-ink-soft dark:bg-paper dark:text-ink">
        <span class="num grid h-10 min-w-10 place-items-center rounded-full bg-brand-600 px-2 font-bold text-white" x-text="$store.basket.count"
              x-effect="$store.basket.count; $el.classList.remove('animate-bump'); void $el.offsetWidth; $el.classList.add('animate-bump')"></span>
        <span class="font-semibold">Checkout</span>
        <span class="display num ml-auto text-lg font-bold" x-text="money($store.basket.subtotal)"></span>
    </a>
</div>
@endsection
