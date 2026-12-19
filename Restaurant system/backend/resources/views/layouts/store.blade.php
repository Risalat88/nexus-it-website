<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#15803d" media="(prefers-color-scheme: light)">
    <meta name="theme-color" content="#0c0a09" media="(prefers-color-scheme: dark)">
    <meta name="color-scheme" content="light dark">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="default">
    <meta name="apple-mobile-web-app-title" content="{{ config('app.name') }}">
    <link rel="manifest" href="/manifest.json">
    <link rel="apple-touch-icon" href="/icons/apple-touch-icon.png">
    <title>@yield('title', config('app.name'))</title>
    <script>window.STORE = {{ Js::from(['discounts' => config('system.plan_discounts')]) }};</script>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="antialiased">
    <a href="#main" class="sr-only focus:not-sr-only focus:fixed focus:left-2 focus:top-2 focus:z-50 focus:rounded-lg focus:bg-white focus:px-3 focus:py-2 focus:text-stone-900">Skip to content</a>
    <header class="sticky top-0 z-20 border-b border-stone-200/70 bg-white/85 pt-[env(safe-area-inset-top)] backdrop-blur dark:border-stone-800 dark:bg-stone-950/85">
        <div class="mx-auto flex h-14 max-w-xl items-center justify-between px-4">
            <a href="/" class="flex items-center gap-2 text-lg font-bold tracking-tight">
                <span class="grid h-8 w-8 place-items-center rounded-lg bg-brand-600 text-sm text-white" aria-hidden="true">{{ mb_substr(config('app.name'), 0, 1) }}</span>
                {{ config('app.name') }}
            </a>
            <a href="/checkout" x-data class="relative flex items-center gap-1.5 rounded-full px-3 py-1.5 text-sm font-medium hover:bg-stone-100 dark:hover:bg-stone-800"
               :aria-label="`Basket, ${$store.basket.count} items`">
                <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 6h15l-1.5 9h-12z"/><path d="M6 6 5 3H2"/><circle cx="9" cy="20" r="1.5"/><circle cx="18" cy="20" r="1.5"/></svg>
                Basket
                <span x-cloak x-show="$store.basket.count" x-text="$store.basket.count"
                      class="min-w-5 rounded-full bg-brand-600 px-1.5 py-0.5 text-center text-xs text-white"></span>
            </a>
        </div>
        <p x-data="{ online: navigator.onLine }" @online.window="online = true" @offline.window="online = false" x-cloak x-show="!online" role="status"
           class="bg-amber-400 px-4 py-1.5 text-center text-sm font-medium text-stone-950">You're offline. We'll refresh when you're back.</p>
    </header>
    <main id="main" class="mx-auto max-w-xl px-4 pb-32 pt-4">
        @yield('content')
    </main>
</body>
</html>
