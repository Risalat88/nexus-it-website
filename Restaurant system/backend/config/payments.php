<?php

$mode = env('MFS_MODE', 'trxid');

return [

    // trxid | official_api (mutually exclusive). Unknown values fall back to manual TrxID.
    'mfs_mode' => in_array($mode, ['trxid', 'official_api'], true) ? $mode : 'trxid',

    // Optional 3rd-party SMS reader (trxid mode). Unset = webhook returns 404.
    'sms_reader' => [
        'secret' => env('MFS_SMS_READER_SECRET'),
    ],

    'bkash' => [
        'base_url' => env('BKASH_BASE_URL'),
        'app_key' => env('BKASH_APP_KEY'),
        'app_secret' => env('BKASH_APP_SECRET'),
        'username' => env('BKASH_USERNAME'),
        'password' => env('BKASH_PASSWORD'),
    ],

    'nagad' => [
        'base_url' => env('NAGAD_BASE_URL'),
        'merchant_id' => env('NAGAD_MERCHANT_ID'),
        'merchant_number' => env('NAGAD_MERCHANT_NUMBER'),
        'public_key' => env('NAGAD_PUBLIC_KEY'),
        'private_key' => env('NAGAD_PRIVATE_KEY'),
    ],

];
