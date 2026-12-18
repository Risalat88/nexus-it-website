<?php

use App\Http\Controllers\MfsPaymentController;
use App\Http\Controllers\SystemManifestController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    Route::get('system/manifest', SystemManifestController::class);

    Route::post('payments/{provider}/callback', [MfsPaymentController::class, 'officialCallback'])
        ->whereIn('provider', ['bkash', 'nagad'])
        ->middleware('mfs.mode:official_api');

    Route::post('payments/{payment}/trxid/approve', [MfsPaymentController::class, 'approveTrxId'])
        ->middleware('mfs.mode:trxid');
});
