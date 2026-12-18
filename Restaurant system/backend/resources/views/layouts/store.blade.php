<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#15803d">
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
<body class="bg-stone-50 text-stone-900 antialiased">
    <header class="sticky top-0 z-20 border-b border-stone-200 bg-white/90 pt-[env(safe-area-inset-top)] backdrop-blur">
        <div class="mx-auto flex h-14 max-w-xl items-center justify-between px-4">
            <a href="/" class="text-lg font-bold text-green-700">{{ config('app.name') }}</a>
            <a href="/checkout" x-data class="relative rounded-full px-3 py-1.5 text-sm font-medium hover:bg-stone-100">
                Basket
                <span x-cloak x-show="$store.basket.count" x-text="$store.basket.count"
                      class="ml-1 rounded-full bg-green-700 px-2 py-0.5 text-xs text-white"></span>
            </a>
        </div>
    </header>
    <main class="mx-auto max-w-xl px-4 pb-32 pt-4">
        @yield('content')
    </main>
</body>
</html>
