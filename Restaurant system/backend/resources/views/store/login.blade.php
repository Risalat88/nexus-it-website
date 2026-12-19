@extends('layouts.store')

@section('title', 'Sign in')

@section('content')
<div x-data="login" class="mx-auto mt-8 max-w-sm">
    <div class="card space-y-5 p-6">
        <div>
            <h1 class="text-2xl font-bold tracking-tight">Sign in</h1>
            <p class="mt-1 text-sm muted" x-text="sent ? `We sent a 6-digit code to ${phone}.` : 'No password needed — we text you a code.'"></p>
        </div>
        <form x-show="!sent" @submit.prevent="send" class="space-y-3">
            <label class="block text-sm font-medium" for="phone">Mobile number</label>
            <input id="phone" x-model="phone" inputmode="numeric" autocomplete="tel" placeholder="01XXXXXXXXX" pattern="01[3-9][0-9]{8}" required class="input px-4 py-3 text-lg">
            <button :disabled="busy" class="btn-primary w-full" x-text="busy ? 'Sending…' : 'Send code by SMS'"></button>
        </form>
        <form x-cloak x-show="sent" @submit.prevent="verify" class="space-y-3">
            <label class="sr-only" for="code">6-digit code</label>
            <input id="code" x-model="code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" pattern="[0-9]{6}" required
                   x-effect="sent && $nextTick(() => $el.focus())" class="input py-3 text-center font-mono text-2xl tracking-[0.5em]">
            <button :disabled="busy" class="btn-primary w-full" x-text="busy ? 'Checking…' : 'Verify'"></button>
            <button type="button" @click="sent = false; code = ''" class="w-full text-sm muted underline">Change number</button>
        </form>
        <p x-cloak x-show="error" x-text="error" role="alert" class="note note-bad"></p>
    </div>
</div>
@endsection
