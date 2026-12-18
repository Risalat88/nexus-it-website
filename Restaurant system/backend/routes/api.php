<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\KitchenController;
use App\Http\Controllers\Manager\InventoryController;
use App\Http\Controllers\Manager\OrderController as ManagerOrderController;
use App\Http\Controllers\Manager\TrxIdApprovalController;
use App\Http\Controllers\MenuAvailabilityController;
use App\Http\Controllers\MfsPaymentController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\PublicController;
use App\Http\Controllers\RiderController;
use App\Http\Controllers\SubscriptionController;
use App\Http\Controllers\SystemManifestController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    Route::get('system/manifest', SystemManifestController::class);
    Route::get('menu/availability', MenuAvailabilityController::class);
    Route::get('delivery-zones', [PublicController::class, 'zones']);
    Route::get('push/vapid-key', [PublicController::class, 'vapidKey']);
    Route::post('auth/otp', [AuthController::class, 'requestOtp'])->middleware('throttle:5,1');
    Route::post('auth/otp/verify', [AuthController::class, 'verifyOtp'])->middleware('throttle:10,1');

    Route::prefix('manager')->middleware(['auth:sanctum', 'role:manager,owner'])->controller(InventoryController::class)->group(function () {
        Route::post('pantry/restocks', 'restock');
        Route::post('pantry/wastage', 'wastage');
        Route::get('capacity', 'capacity');
        Route::post('quotas/publish', 'publish');
        Route::post('orders/{order}/quota/commit', 'commitQuota');
        Route::post('orders/{order}/bom/deduct', 'deductBom');
    });

    Route::prefix('manager')->middleware(['auth:sanctum', 'role:manager,owner'])->controller(ManagerOrderController::class)->group(function () {
        Route::post('orders/{order}/accept', 'accept');
        Route::post('orders/{order}/cancel', 'cancel');
    });

    Route::middleware(['auth:sanctum', 'role:customer'])->group(function () {
        Route::get('me', [CustomerController::class, 'me']);
        Route::get('orders', [CustomerController::class, 'orders']);
        Route::post('push/subscribe', [CustomerController::class, 'subscribePush']);
        Route::post('orders', [OrderController::class, 'store'])->middleware('throttle:10,1');
        Route::get('orders/{order}/tracking', [OrderController::class, 'tracking']);
        Route::post('subscriptions', [SubscriptionController::class, 'store']);
        Route::get('subscriptions/{subscription}/calendar', [SubscriptionController::class, 'calendar']);
        Route::patch('subscriptions/{subscription}/calendar/{date}', [SubscriptionController::class, 'updateDay'])
            ->where('date', '\d{4}-\d{2}-\d{2}');
    });

    Route::prefix('kitchen')->middleware(['auth:sanctum', 'role:kitchen,manager,owner'])->controller(KitchenController::class)->group(function () {
        Route::post('orders/{order}/status', 'status');
        Route::post('orders/{order}/handover', 'handover')->middleware('throttle:10,1');
        Route::get('prep-sheet', 'prepSheet');
    });

    Route::prefix('rider')->middleware(['auth:sanctum', 'role:rider'])->controller(RiderController::class)->group(function () {
        Route::get('gigs', 'gigs');
        Route::get('orders/{order}', 'show');
        Route::post('orders/{order}/claim', 'claim');
        Route::post('orders/{order}/location', 'location')->middleware('throttle:30,1');
        Route::post('orders/{order}/deliver', 'deliver');
        Route::post('rewards/redeem', 'redeem');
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
