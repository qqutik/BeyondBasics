<?php

declare(strict_types=1);

use App\Modules\Billing\Http\Controllers\CheckoutController;
use App\Modules\Billing\Http\Controllers\CouponController;
use App\Modules\Billing\Http\Controllers\OrderController;
use App\Modules\Billing\Http\Controllers\RefundController;
use App\Modules\Billing\Http\Controllers\WebhookController;

Route::middleware('auth:api')->group(function (): void {

    Route::post('checkout', [CheckoutController::class, 'store'])->middleware('throttle:checkout');

    Route::get('orders', [OrderController::class, 'index']);
    Route::get('orders/{uuid}', [OrderController::class, 'show'])->whereUuid('uuid');
    // Shares the checkout limit: it calls the payment provider too.
    Route::post('orders/{uuid}/refund', [RefundController::class, 'store'])->whereUuid('uuid')->middleware('throttle:checkout');

    // Limited, otherwise codes could be guessed one by one.
    Route::post('coupons/validate', [CouponController::class, 'validate'])->middleware('throttle:coupon');

    Route::middleware('role:admin')->controller(CouponController::class)->group(function (): void {
        Route::get('coupons', 'index');
        Route::post('coupons', 'store');
        // At most 18 digits: a longer number does not fit into an integer.
        Route::get('coupons/{couponId}', 'show')->where('couponId', '[0-9]{1,18}');
        Route::put('coupons/{couponId}', 'update')->where('couponId', '[0-9]{1,18}');
        Route::delete('coupons/{couponId}', 'destroy')->where('couponId', '[0-9]{1,18}');
    });
});

// No login: the provider proves itself with a signature of the body. An unknown provider is a 404.
Route::post('webhooks/{provider}', [WebhookController::class, 'store']);
