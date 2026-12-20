<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\DccController;
use App\Http\Controllers\DeskController;
use App\Http\Controllers\KitchenController;
use App\Http\Controllers\Manager\InventoryController;
use App\Http\Controllers\Manager\OrderController as ManagerOrderController;
use App\Http\Controllers\Manager\TrxIdApprovalController;
use App\Http\Controllers\MenuAvailabilityController;
use App\Http\Controllers\MfsPaymentController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\Owner\ExportController as OwnerExportController;
use App\Http\Controllers\PublicController;
use App\Http\Controllers\RiderController;
use App\Http\Controllers\SubscriptionController;
use App\Http\Controllers\SystemManifestController;
use App\Services\OwnerExportService;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    Route::get('system/manifest', SystemManifestController::class);
    Route::get('menu/availability', MenuAvailabilityController::class);
    Route::get('delivery-zones', [PublicController::class, 'zones']);
    Route::get('push/vapid-key', [PublicController::class, 'vapidKey']);
    Route::post('auth/otp', [AuthController::class, 'requestOtp'])->middleware('throttle:5,1,otp-send');
    Route::post('auth/otp/verify', [AuthController::class, 'verifyOtp'])->middleware('throttle:10,1,otp-verify');
    Route::post('auth/logout', [AuthController::class, 'logout'])->middleware('auth:sanctum');

    Route::prefix('manager')->middleware(['auth:sanctum', 'role:manager,owner'])->controller(InventoryController::class)->group(function () {
        Route::post('pantry/restocks', 'restock');
        Route::post('pantry/wastage', 'wastage');
        Route::get('capacity', 'capacity');
        Route::post('quotas/publish', 'publish');
        Route::post('orders/{order}/quota/commit', 'commitQuota');
        Route::post('orders/{order}/bom/deduct', 'deductBom');
    });

    Route::prefix('manager')->middleware(['auth:sanctum', 'role:manager,owner'])->controller(ManagerOrderController::class)->group(function () {
        Route::get('orders', 'index');
        Route::post('orders/{order}/accept', 'accept');
        Route::post('orders/{order}/cancel', 'cancel');
    });

    Route::middleware(['auth:sanctum', 'role:customer'])->group(function () {
        Route::get('me', [CustomerController::class, 'me']);
        Route::get('orders', [CustomerController::class, 'orders']);
        Route::post('push/subscribe', [CustomerController::class, 'subscribePush']);
        Route::post('orders', [OrderController::class, 'store'])->middleware(['license.open', 'throttle:10,1,orders']);
        Route::get('orders/{order}/tracking', [OrderController::class, 'tracking']);
        Route::post('subscriptions', [SubscriptionController::class, 'store'])->middleware('license.open');
        Route::get('subscriptions/{subscription}/calendar', [SubscriptionController::class, 'calendar']);
        Route::patch('subscriptions/{subscription}/calendar/{date}', [SubscriptionController::class, 'updateDay'])
            ->where('date', '\d{4}-\d{2}-\d{2}');
    });

    // Data ownership: no license.open here, so exports keep working under read_only_locked.
    Route::get('owner/export/{dataset}', OwnerExportController::class)
        ->whereIn('dataset', OwnerExportService::DATASETS)
        ->middleware(['auth:sanctum', 'role:manager,owner', 'throttle:10,1,owner-export']);

    Route::post('kitchen/wastage', [InventoryController::class, 'wastage'])->middleware(['auth:sanctum', 'role:kitchen,manager,owner']);
    Route::prefix('kitchen')->middleware(['auth:sanctum', 'role:kitchen,manager,owner'])->controller(KitchenController::class)->group(function () {
        Route::post('orders/{order}/status', 'status');
        Route::post('orders/{order}/handover', 'handover')->middleware('throttle:10,1,handover');
        Route::get('prep-sheet', 'prepSheet');
    });

    Route::prefix('rider')->middleware(['auth:sanctum', 'role:rider'])->controller(RiderController::class)->group(function () {
        Route::get('me', 'me');
        Route::post('online', 'online');
        Route::get('gigs', 'gigs');
        Route::get('orders/{order}', 'show');
        Route::post('orders/{order}/claim', 'claim');
        Route::post('orders/{order}/location', 'location')->middleware('throttle:30,1,gps');
        Route::post('orders/{order}/deliver', 'deliver')->middleware('throttle:10,1,deliver'); // 4-digit customer code
        Route::post('rewards/redeem', 'redeem');
    });

    // Restaurant ops: Client PC in hybrid (desk/login), Manager/Kitchen phone apps in mobile_only (auth/staff/login).
    Route::post('desk/login', [DeskController::class, 'login'])->middleware('throttle:10,1,desk-login');
    Route::post('auth/staff/login', [AuthController::class, 'staffLogin'])->middleware('throttle:10,1,staff-login');
    Route::prefix('desk')->middleware(['auth:sanctum', 'desk.token'])->controller(DeskController::class)->group(function () {
        Route::get('sync', 'sync')->middleware('role:cashier,kitchen,manager,owner');
        Route::post('alarms/{alarm}/ack', 'ackAlarm')->middleware('role:kitchen,manager,owner');
        Route::middleware('role:cashier,manager,owner')->group(function () {
            Route::post('dine-in', 'dineIn');
            Route::post('dine-in/settle', 'settle');
        });
        Route::middleware('role:manager,owner')->group(function () {
            Route::patch('records/{table}/{id}', 'update')->whereNumber('id');
            Route::get('journal', 'journal');
            Route::post('journal/{entry}/reverse', 'reverse')->middleware('throttle:5,1,reverse');
        });
        Route::get('reports/pnl', 'pnl')->middleware('role:owner');
    });

    Route::post('checkout/mfs', [MfsPaymentController::class, 'checkout'])->middleware(['license.open', 'auth:sanctum', 'role:customer', 'throttle:10,1,mfs-checkout']);

    // mfs.mode runs first so disabled routes are 404 even before auth.
    Route::middleware('mfs.mode:trxid')->group(function () {
        Route::post('payments/{payment}/trxid', [MfsPaymentController::class, 'submitTrxId'])->middleware(['license.open', 'auth:sanctum', 'role:customer', 'throttle:10,1,mfs-trxid']);
        Route::post('payments/sms-reader/webhook', [MfsPaymentController::class, 'smsReaderWebhook']);
        Route::post('manager/orders/{order}/approve-trxid', TrxIdApprovalController::class)
            ->middleware(['auth:sanctum', 'role:manager,owner', 'throttle:30,1,trxid-approve']);
    });

    Route::post('payments/{provider}/callback', [MfsPaymentController::class, 'officialCallback'])
        ->whereIn('provider', ['bkash', 'nagad'])
        ->middleware('mfs.mode:official_api');
});

// Developer Diagnostics PC: per-client HMAC keys only (no user session), rate-limited per key, every call audited.
Route::prefix('dcc/v1')->middleware(['throttle:dcc', 'dcc.hmac'])->controller(DccController::class)->group(function () {
    Route::get('health', 'health');
    Route::post('repair/{action}', 'repair');
    Route::post('license', 'license');
});
