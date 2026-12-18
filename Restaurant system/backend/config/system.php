<?php

$setupType = env('SETUP_TYPE', 'mobile_only');

return [

    // mobile_only | hybrid
    'setup_type' => in_array($setupType, ['mobile_only', 'hybrid'], true) ? $setupType : 'mobile_only',

    'verticals' => ['restaurant', 'isp'],

    'active_verticals' => array_filter(array_map('trim', explode(',', env('ACTIVE_VERTICALS', 'restaurant')))),

];
