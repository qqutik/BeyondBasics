<?php

declare(strict_types=1);

use App\Modules\Billing\Http\Controllers\CheckoutController;
use App\Modules\Billing\Http\Controllers\OrderController;
use App\Modules\Billing\Http\Controllers\WebhookController;

Route::middleware('auth:api')->group(function (): void {

    Route::post('checkout', [CheckoutController::class, 'store'])->middleware('throttle:checkout');

    Route::get('orders', [OrderController::class, 'index']);
    Route::get('orders/{uuid}', [OrderController::class, 'show'])->whereUuid('uuid');
});

// No login: the provider proves itself with a signature of the body. An unknown provider is a 404.
Route::post('webhooks/{provider}', [WebhookController::class, 'store']);
