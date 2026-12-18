@extends('layouts.store')

@section('title', 'Checkout')

@section('content')
<div x-data="checkout" x-cloak class="space-y-4">
    <h1 class="text-xl font-bold">Checkout</h1>

    <template x-if="!mfs">
        <div class="space-y-4">
            <p x-show="!$store.basket.count" class="py-10 text-center text-stone-500">Your basket is empty. <a href="/" class="underline">Browse the menu</a></p>
            <ul x-show="$store.basket.count" class="divide-y divide-stone-100 rounded-xl bg-white shadow-sm">
                <template x-for="l in $store.basket.items" :key="l.key">
                    <li class="flex items-center justify-between gap-2 p-3">
                        <div class="min-w-0">
                            <p class="font-medium" x-text="l.name"></p>
                            <p class="truncate text-xs text-stone-500" x-text="[l.brand, l.summary].filter(Boolean).join(' · ')"></p>
                        </div>
                        <div class="flex shrink-0 items-center gap-2">
                            <button @click="$store.basket.change(l.key, -1)" class="h-8 w-8 rounded-full border" aria-label="Less">−</button>
                            <span x-text="l.qty" class="w-5 text-center"></span>
                            <button @click="$store.basket.change(l.key, 1)" class="h-8 w-8 rounded-full border" aria-label="More">+</button>
                            <span class="w-20 text-right text-sm" x-text="money(l.unit * l.qty)"></span>
                        </div>
                    </li>
                </template>
            </ul>

            <div x-show="$store.basket.count" class="space-y-3 rounded-xl bg-white p-4 shadow-sm">
                <label class="block text-sm font-medium">Delivery area
                    <select x-model.number="zone" class="mt-1 block w-full rounded-xl border border-stone-300 px-3 py-2">
                        <template x-for="z in zones" :key="z.id"><option :value="z.id" x-text="`${z.name} · ${money(z.base_fee)} · ~${z.sla_minutes} min`"></option></template>
                    </select>
                </label>
                <div class="flex items-center justify-between text-sm">
                    <span x-text="lat ? `Drop pin set (${lat.toFixed(5)}, ${lng.toFixed(5)})` : 'Drop pin not set'"></span>
                    <button @click="locate" class="font-semibold text-green-700 underline">Use my location</button>
                </div>
                <p x-show="$store.basket.piggyback" class="text-sm text-green-800">Riding with your meal-plan delivery: free delivery before the cutoff.</p>

                <fieldset class="space-y-2">
                    <legend class="text-sm font-medium">Payment</legend>
                    <label class="flex items-center gap-2"><input type="radio" value="cod" x-model="pay"> Cash on delivery</label>
                    <template x-if="mfsMode === 'trxid'">
                        <div class="space-y-2">
                            <label class="flex items-center gap-2"><input type="radio" value="bkash" x-model="pay"> bKash (Send Money)</label>
                            <label class="flex items-center gap-2"><input type="radio" value="nagad" x-model="pay"> Nagad (Send Money)</label>
                        </div>
                    </template>
                </fieldset>

                <dl class="space-y-1 border-t border-stone-100 pt-3 text-sm">
                    <div class="flex justify-between"><dt>Food</dt><dd x-text="money($store.basket.subtotal)"></dd></div>
                    <div class="flex justify-between"><dt>Delivery</dt><dd x-text="money(fee)"></dd></div>
                    <div class="flex justify-between text-base font-semibold"><dt>Total</dt><dd x-text="money($store.basket.subtotal + fee)"></dd></div>
                </dl>
                <p class="text-xs text-stone-500">VAT, if any, is added when you place the order.</p>
                <button :disabled="busy || !lat" @click="place" class="btn-primary w-full">Place order</button>
            </div>
        </div>
    </template>

    {{-- Personal bKash/Nagad: Send Money to the shown number, then submit the TrxID. --}}
    <template x-if="mfs">
        <form @submit.prevent="submitTrx" class="space-y-4 rounded-xl bg-white p-4 shadow-sm">
            <p class="rounded-lg bg-red-50 p-3 text-sm font-semibold text-red-800">Use <u>Send Money</u> only. Do not use Cash Out or Payment.</p>
            <dl class="grid grid-cols-2 gap-y-2 text-sm">
                <dt class="text-stone-500" x-text="mfs.provider === 'bkash' ? 'bKash number' : 'Nagad number'"></dt>
                <dd class="text-right font-mono text-lg font-bold" x-text="mfs.send_to"></dd>
                <dt class="text-stone-500">Exact amount</dt><dd class="text-right text-lg font-bold" x-text="money(mfs.amount)"></dd>
                <dt class="text-stone-500">Pay before</dt><dd class="text-right" x-text="time(mfs.expires_at)"></dd>
            </dl>
            <label class="block text-sm font-medium">TrxID
                <input x-model="trx" required minlength="8" maxlength="20" pattern="[A-Za-z0-9]+" autocapitalize="characters" class="mt-1 block w-full rounded-xl border border-stone-300 px-3 py-2 font-mono uppercase">
            </label>
            <label class="block text-sm font-medium">Last 4 digits of the number you sent from
                <input x-model="last4" required inputmode="numeric" pattern="[0-9]{4}" maxlength="4" class="mt-1 block w-full rounded-xl border border-stone-300 px-3 py-2">
            </label>
            <button :disabled="busy" class="btn-primary w-full">Submit payment</button>
        </form>
    </template>

    <p x-show="error" x-text="error" role="alert" class="text-sm text-red-600"></p>
</div>
@endsection
