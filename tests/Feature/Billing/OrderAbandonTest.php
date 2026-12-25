<?php

declare(strict_types=1);

use App\Modules\Billing\Enums\OrderStatusEnum;
use App\Modules\Billing\Models\Order;
use App\Modules\Billing\Services\CouponService;
use App\Modules\Billing\Services\OrderService;

it('closes a pending order and gives its coupon use back', function (OrderStatusEnum $statusEnum) {
    $coupon = billingCoupon(['max_uses' => 1]);
    $order = app(CouponService::class)->reserve($coupon, fn (): Order => billingOrder(['coupon_id' => $coupon->id]));

    $abandoned = app(OrderService::class)->abandon($order->id, $statusEnum);

    expect($abandoned)->toBeTrue()
        ->and($order->refresh()->status)->toBe($statusEnum)
        ->and($coupon->refresh()->used_count)->toBe(0);
})->with([
    'failed' => OrderStatusEnum::FAILED,
    'expired' => OrderStatusEnum::EXPIRED,
    'canceled' => OrderStatusEnum::CANCELED,
]);

it('closes a pending order without a coupon', function () {
    $order = billingOrder();

    expect(app(OrderService::class)->abandon($order->id, OrderStatusEnum::EXPIRED))->toBeTrue()
        ->and($order->refresh()->status)->toBe(OrderStatusEnum::EXPIRED);
});

it('leaves an order that is no longer pending and its coupon alone', function (OrderStatusEnum $current) {
    $coupon = billingCoupon();
    $order = app(CouponService::class)
        ->reserve($coupon, fn (): Order => billingOrder(['coupon_id' => $coupon->id], $current));

    expect(app(OrderService::class)->abandon($order->id, OrderStatusEnum::EXPIRED))->toBeFalse()
        ->and($order->refresh()->status)->toBe($current)
        ->and($coupon->refresh()->used_count)->toBe(1);
})->with([
    'paid' => OrderStatusEnum::SUCCESS,
    'already canceled' => OrderStatusEnum::CANCELED,
]);

it('refuses to abandon an order as paid', function () {
    app(OrderService::class)->abandon(billingOrder()->id, OrderStatusEnum::SUCCESS);
})->throws(InvalidArgumentException::class);
