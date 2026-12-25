<?php

declare(strict_types=1);

use App\Modules\Billing\Http\Controllers\CheckoutController;
use App\Modules\Billing\Http\Controllers\OrderController;

Route::middleware('auth:api')->group(function (): void {

    Route::post('checkout', [CheckoutController::class, 'store'])->middleware('throttle:checkout');

    Route::get('orders', [OrderController::class, 'index']);
    Route::get('orders/{uuid}', [OrderController::class, 'show'])->whereUuid('uuid');
});
