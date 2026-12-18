@extends('layouts.store')

@section('title', 'Sign in')

@section('content')
<div x-data="login" class="mx-auto mt-10 max-w-sm space-y-4">
    <h1 class="text-2xl font-bold">Sign in</h1>
    <form x-show="!sent" @submit.prevent="send" class="space-y-3">
        <label class="block text-sm font-medium" for="phone">Mobile number</label>
        <input id="phone" x-model="phone" inputmode="numeric" autocomplete="tel" placeholder="01XXXXXXXXX" pattern="01[3-9][0-9]{8}" required
               class="w-full rounded-xl border border-stone-300 px-4 py-3 text-lg">
        <button :disabled="busy" class="btn-primary w-full">Send code by SMS</button>
    </form>
    <form x-cloak x-show="sent" @submit.prevent="verify" class="space-y-3">
        <label class="block text-sm font-medium" for="code">6-digit code sent to <span x-text="phone"></span></label>
        <input id="code" x-model="code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" pattern="[0-9]{6}" required
               class="w-full rounded-xl border border-stone-300 px-4 py-3 text-center text-2xl tracking-[0.5em]">
        <button :disabled="busy" class="btn-primary w-full">Verify</button>
        <button type="button" @click="sent = false; code = ''" class="w-full text-sm text-stone-600 underline">Change number</button>
    </form>
    <p x-cloak x-show="error" x-text="error" role="alert" class="text-sm text-red-600"></p>
</div>
@endsection
