<?php

$setupType = env('SETUP_TYPE', 'mobile_only');

return [

    // mobile_only | hybrid
    'setup_type' => in_array($setupType, ['mobile_only', 'hybrid'], true) ? $setupType : 'mobile_only',

    'verticals' => ['restaurant', 'isp'],

    'active_verticals' => array_filter(array_map('trim', explode(',', env('ACTIVE_VERTICALS', 'restaurant')))),

    // Changes to a subscription day close at this time on the evening before (app timezone).
    'subscription_cutoff' => env('SUBSCRIPTION_CUTOFF', '20:00'),

    // Share of the food subtotal charged as VAT (e.g. 0.05). 0 until confirmed.
    'vat_rate' => (float) env('VAT_RATE', 0),

    // Rider reward meals cost ceil(price * this) points.
    'reward_points_per_taka' => (float) env('REWARD_POINTS_PER_TAKA', 1),

    'on_time_bonus_points' => (int) env('ON_TIME_BONUS_POINTS', 10),

    // vps_cloudpanel | whm_reseller | client_byo; unset = guessed from the cache store (redis -> VPS).
    'hosting_type' => in_array(env('HOSTING_TYPE'), ['vps_cloudpanel', 'whm_reseller', 'client_byo'], true) ? env('HOSTING_TYPE') : null,

    // true only for high-volume tenants with a Supervisor worker; otherwise Cron drains the queue with --stop-when-empty.
    'queue_supervised' => (bool) env('QUEUE_SUPERVISED', false),

    // Oldest app build still supported; the Developer Diagnostics PC flags anything older.
    'min_app_version' => env('MIN_APP_VERSION', '0.1.0'),

    // Meal plan discount vs ordering the same meals one by one.
    'plan_discounts' => [15 => 0.15, 20 => 0.175, 30 => 0.20],

    // Web Push (PWA). Generate once: php artisan webpush:vapid
    'vapid' => [
        'subject' => env('VAPID_SUBJECT', env('APP_URL')),
        'public_key' => env('VAPID_PUBLIC_KEY'),
        'private_key' => env('VAPID_PRIVATE_KEY'),
    ],

];
