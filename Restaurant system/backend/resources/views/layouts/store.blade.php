<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#f8f3ea" media="(prefers-color-scheme: light)">
    <meta name="theme-color" content="#1f1a15" media="(prefers-color-scheme: dark)">
    <meta name="color-scheme" content="light dark">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="default">
    <meta name="apple-mobile-web-app-title" content="{{ config('app.name') }}">
    <link rel="preload" href="/fonts/bricolage.woff2" as="font" type="font/woff2" crossorigin>
    <link rel="manifest" href="/manifest.json">
    <link rel="apple-touch-icon" href="/icons/apple-touch-icon.png">
    <title>@yield('title', config('app.name'))</title>
    <script>window.STORE = {{ Js::from(['discounts' => config('system.plan_discounts'), 'googleMapsKey' => config('services.google_maps.browser_key')]) }};</script>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="antialiased">
    <a href="#main" class="sr-only focus:not-sr-only focus:fixed focus:left-2 focus:top-2 focus:z-50 focus:rounded-lg focus:bg-white focus:px-3 focus:py-2 focus:text-ink">Skip to content</a>
    <header class="sticky top-0 z-20 bg-paper/80 pt-[env(safe-area-inset-top)] backdrop-blur-md dark:bg-ink/80">
        <div class="mx-auto flex h-16 max-w-xl items-center justify-between px-4">
            <a href="/" class="display text-2xl font-extrabold tracking-tight">
                {{ config('app.name') }}<span class="text-brand-600">.</span>
            </a>
            <div class="flex items-center gap-1">
            <button type="button" x-data x-cloak x-show="$store.auth.signedIn" @click="$store.auth.signOut()"
                    class="rounded-full px-3 py-1.5 text-sm font-semibold text-stone-500 transition hover:bg-white dark:hover:bg-white/5">Sign out</button>
            <a href="/checkout" x-data class="flex items-center gap-2 rounded-full py-1.5 pl-3 pr-1.5 text-sm font-semibold transition hover:bg-white dark:hover:bg-white/5"
               :aria-label="`Basket, ${$store.basket.count} items`">
                <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 8h14l-1.2 11.1a1 1 0 0 1-1 .9H7.2a1 1 0 0 1-1-.9z"/><path d="M9 8V6a3 3 0 0 1 6 0v2"/></svg>
                Basket
                <span x-text="$store.basket.count" x-effect="$store.basket.count; $el.classList.remove('animate-bump'); void $el.offsetWidth; $el.classList.add('animate-bump')"
                      :class="$store.basket.count ? 'bg-brand-600 text-white' : 'bg-ink/5 text-stone-500 dark:bg-white/10'"
                      class="num grid h-7 min-w-7 place-items-center rounded-full px-2 text-xs transition-colors"></span>
            </a>
            </div>
        </div>
        <p x-data="{ online: navigator.onLine }" @online.window="online = true" @offline.window="online = false" x-cloak x-show="!online" x-transition role="status"
           class="bg-turmeric px-4 py-1.5 text-center text-sm font-semibold text-ink">You're offline. We'll refresh when you're back.</p>
        <p x-data x-cloak x-show="$store.shop.paused" role="status"
           class="bg-ink px-4 py-2 text-center text-sm font-semibold text-paper dark:bg-paper dark:text-ink">Online ordering temporarily paused. You can still track your orders.</p>
    </header>
    <main id="main" class="mx-auto max-w-xl px-4 pb-32 pt-4">
        @yield('content')
    </main>
</body>
</html>
