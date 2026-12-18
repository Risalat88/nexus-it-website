<?php

use Illuminate\Support\Facades\Route;

Route::view('/', 'store.home');
Route::view('/login', 'store.login');
Route::view('/checkout', 'store.checkout');
Route::get('/orders/{orderId}', fn (int $orderId) => view('store.track', ['orderId' => $orderId]))->whereNumber('orderId');
Route::get('/plans/{subscriptionId}', fn (int $subscriptionId) => view('store.plan', ['subscriptionId' => $subscriptionId]))->whereNumber('subscriptionId');
Route::get('/manifest.json', fn () => response()->json([
    'name' => config('app.name'), 'short_name' => config('app.name'), 'start_url' => '/', 'scope' => '/', 'display' => 'standalone',
    'background_color' => '#fafaf9', 'theme_color' => '#15803d',
    'icons' => [
        ['src' => '/icons/icon-192.png', 'sizes' => '192x192', 'type' => 'image/png'],
        ['src' => '/icons/icon-512.png', 'sizes' => '512x512', 'type' => 'image/png'],
        ['src' => '/icons/icon-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
    ],
], headers: ['Content-Type' => 'application/manifest+json']));
