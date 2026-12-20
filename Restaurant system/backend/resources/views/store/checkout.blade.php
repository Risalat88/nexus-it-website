@extends('layouts.store')

@section('title', 'Checkout')

@section('content')
<div x-data="checkout" x-cloak class="space-y-4">
    <h1 class="rise text-4xl font-extrabold">Checkout</h1>

    <template x-if="!mfs">
        <div class="space-y-4">
            <div x-show="!$store.basket.count" class="card py-12 text-center">
                <p class="muted">Your basket is empty.</p>
                <a href="/" class="btn-primary mt-4">Browse the menu</a>
            </div>
            <ul x-show="$store.basket.count" class="rise card divide-y divide-ink/10 dark:divide-white/10">
                <template x-for="l in $store.basket.items" :key="l.key">
                    <li class="flex items-center justify-between gap-2 p-4">
                        <div class="min-w-0">
                            <p class="font-medium" x-text="l.name"></p>
                            <p class="truncate text-xs muted" x-text="[l.brand, l.summary].filter(Boolean).join(' · ')"></p>
                        </div>
                        <div class="flex shrink-0 items-center gap-2">
                            <div class="flex items-center rounded-full border border-stone-300 dark:border-stone-700">
                                <button @click="$store.basket.change(l.key, -1)" class="h-9 w-9 rounded-full text-lg hover:bg-stone-100 dark:hover:bg-stone-800" :aria-label="`One less ${l.name}`">−</button>
                                <span x-text="l.qty" class="w-6 text-center font-semibold" aria-live="polite"></span>
                                <button @click="$store.basket.change(l.key, 1)" class="h-9 w-9 rounded-full text-lg hover:bg-stone-100 dark:hover:bg-stone-800" :aria-label="`One more ${l.name}`">+</button>
                            </div>
                            <span class="w-20 text-right text-sm font-medium" x-text="money(l.unit * l.qty)"></span>
                        </div>
                    </li>
                </template>
            </ul>

            <div x-show="$store.basket.count" class="rise card space-y-5 p-5" style="--i:2">
                <label class="block text-sm font-medium">Delivery area
                    <select x-model.number="zone" class="input mt-1">
                        <template x-for="z in zones" :key="z.id"><option :value="z.id" x-text="`${z.name} · ${money(z.base_fee)} · ~${z.sla_minutes} min`"></option></template>
                    </select>
                </label>
                <div class="flex items-center justify-between gap-3 rounded-xl border border-dashed p-3 text-sm"
                     :class="lat ? 'border-brand-500 bg-brand-50/60 dark:bg-brand-800/20' : 'border-stone-300 dark:border-stone-700'">
                    <span x-text="lat ? `📍 Drop pin set (${lat.toFixed(4)}, ${lng.toFixed(4)})` : 'Drop pin not set — the rider needs it'"></span>
                    <button @click="locate" class="btn-ghost shrink-0 px-3 py-1.5 text-sm" x-text="lat ? 'Update' : 'Use my location'"></button>
                </div>
                <p x-show="$store.basket.piggyback" class="note note-ok">Riding with your meal-plan delivery: free delivery before the cutoff.</p>

                <fieldset class="space-y-2">
                    <legend class="mb-2 text-sm font-medium">Payment</legend>
                    <template x-for="[v, l] in [['cod', 'Cash on delivery'], ...(mfsMode === 'trxid' ? [['bkash', 'bKash (Send Money)'], ['nagad', 'Nagad (Send Money)']] : [])]" :key="v">
                        <label class="option flex cursor-pointer items-center gap-3 py-3" :class="pay === v && 'option-on'">
                            <input type="radio" :value="v" x-model="pay" class="h-4 w-4 accent-brand-600"> <span class="font-medium" x-text="l"></span>
                        </label>
                    </template>
                </fieldset>

                <dl class="space-y-1.5 border-t border-stone-100 pt-4 text-sm dark:border-stone-800">
                    <div class="flex justify-between"><dt class="muted">Food</dt><dd x-text="money($store.basket.subtotal)"></dd></div>
                    <div class="flex justify-between"><dt class="muted">Delivery</dt><dd x-text="fee ? money(fee) : 'Free'"></dd></div>
                    <div class="flex justify-between pt-1 text-lg font-bold"><dt>Total</dt><dd x-text="money($store.basket.subtotal + fee)"></dd></div>
                </dl>
                <p class="text-xs muted">VAT, if any, is added when you place the order.</p>
                <button :disabled="busy || !lat || $store.shop.paused" @click="place" class="btn-primary w-full" x-text="$store.shop.paused ? 'Online ordering paused' : busy ? 'Placing…' : (lat ? 'Place order' : 'Set your drop pin to continue')"></button>
            </div>
        </div>
    </template>

    {{-- Personal bKash/Nagad: Send Money to the shown number, then submit the TrxID. --}}
    <template x-if="mfs">
        <form @submit.prevent="submitTrx" class="card space-y-5 p-5">
            <p class="note note-bad">Use <u>Send Money</u> only. Do not use Cash Out or Payment.</p>
            <dl class="grid grid-cols-2 gap-y-3 text-sm">
                <dt class="muted" x-text="mfs.provider === 'bkash' ? 'bKash number' : 'Nagad number'"></dt>
                <dd class="text-right font-mono text-lg font-bold" x-text="mfs.send_to"></dd>
                <dt class="muted">Exact amount</dt><dd class="text-right text-lg font-bold" x-text="money(mfs.amount)"></dd>
                <dt class="muted">Pay before</dt><dd class="text-right" x-text="time(mfs.expires_at)"></dd>
            </dl>
            <label class="block text-sm font-medium">TrxID
                <input x-model="trx" required minlength="8" maxlength="20" pattern="[A-Za-z0-9]+" autocapitalize="characters" class="input mt-1 font-mono uppercase">
            </label>
            <label class="block text-sm font-medium">Last 4 digits of the number you sent from
                <input x-model="last4" required inputmode="numeric" pattern="[0-9]{4}" maxlength="4" class="input mt-1">
            </label>
            <button :disabled="busy || $store.shop.paused" class="btn-primary w-full" x-text="busy ? 'Submitting…' : 'Submit payment'"></button>
        </form>
    </template>

    <p x-show="error" x-text="error" role="alert" class="note note-bad"></p>
</div>
@endsection
