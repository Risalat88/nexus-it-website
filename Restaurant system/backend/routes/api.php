<?php

use App\Http\Controllers\Manager\InventoryController;
use App\Http\Controllers\Manager\TrxIdApprovalController;
use App\Http\Controllers\MenuAvailabilityController;
use App\Http\Controllers\MfsPaymentController;
use App\Http\Controllers\SystemManifestController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    Route::get('system/manifest', SystemManifestController::class);
    Route::get('menu/availability', MenuAvailabilityController::class);

    Route::prefix('manager')->middleware(['auth:sanctum', 'role:manager,owner'])->controller(InventoryController::class)->group(function () {
        Route::post('pantry/restocks', 'restock');
        Route::post('pantry/wastage', 'wastage');
        Route::get('capacity', 'capacity');
        Route::post('quotas/publish', 'publish');
        Route::post('orders/{order}/quota/commit', 'commitQuota');
        Route::post('orders/{order}/bom/deduct', 'deductBom');
    });

    Route::post('checkout/mfs', [MfsPaymentController::class, 'checkout'])->middleware('throttle:10,1');

    // mfs.mode runs first so disabled routes are 404 even before auth.
    Route::middleware('mfs.mode:trxid')->group(function () {
        Route::post('payments/{payment}/trxid', [MfsPaymentController::class, 'submitTrxId'])->middleware('throttle:10,1');
        Route::post('payments/sms-reader/webhook', [MfsPaymentController::class, 'smsReaderWebhook']);
        Route::post('manager/orders/{order}/approve-trxid', TrxIdApprovalController::class)
            ->middleware(['auth:sanctum', 'role:manager,owner']);
    });

    Route::post('payments/{provider}/callback', [MfsPaymentController::class, 'officialCallback'])
        ->whereIn('provider', ['bkash', 'nagad'])
        ->middleware('mfs.mode:official_api');
});
