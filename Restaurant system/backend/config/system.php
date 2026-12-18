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

];
