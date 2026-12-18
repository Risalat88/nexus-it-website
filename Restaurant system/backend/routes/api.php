<?php

use App\Http\Controllers\Manager\InventoryController;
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

    Route::post('payments/{provider}/callback', [MfsPaymentController::class, 'officialCallback'])
        ->whereIn('provider', ['bkash', 'nagad'])
        ->middleware('mfs.mode:official_api');

    Route::post('payments/{payment}/trxid/approve', [MfsPaymentController::class, 'approveTrxId'])
        ->middleware('mfs.mode:trxid');
});
