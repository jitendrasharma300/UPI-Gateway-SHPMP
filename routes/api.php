<?php

use App\Http\Controllers\Api\AccountApiController;
use App\Http\Controllers\Api\OrderApiController;
use App\Http\Controllers\Api\RazorpayWebhookController;
use Illuminate\Support\Facades\Route;

// API key and per-IP throttling is handled inside AuthenticateApiKey.
Route::prefix('v1')->group(function () {
    Route::middleware(['api.key'])->group(function () {
        Route::get('accounts', [AccountApiController::class, 'index']);
        Route::get('orders/{orderNo}', [OrderApiController::class, 'show']);
    });

    // Flash-sale order creation has a separate per-merchant key bucket
    // (1000/min by default), while retaining the shared per-IP abuse limit.
    Route::post('orders', [OrderApiController::class, 'store'])->middleware('api.key:order_create');
});

// Public provider callback: stateless, authenticated by its per-account HMAC.
Route::post('webhooks/razorpay/{environment}/{accountId}', [RazorpayWebhookController::class, 'receive'])
    ->whereIn('environment', ['sandbox', 'live'])->whereNumber('accountId')
    ->middleware('throttle:1200,1')->name('razorpay.webhook');

Route::post('webhooks/bank/{accountId}', [\App\Http\Controllers\BankSetupController::class, 'callback'])
    ->whereNumber('accountId')->middleware('throttle:60,1')->name('bank.callback');
