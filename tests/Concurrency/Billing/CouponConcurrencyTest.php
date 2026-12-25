<?php

declare(strict_types=1);

use App\Modules\Billing\Enums\OrderStatusEnum;
use App\Modules\Billing\Models\Coupon;
use App\Modules\Billing\Services\CouponService;
use App\Modules\Billing\Services\OrderService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

it('never gives out more uses than the coupon has', function () {
    $couponId = billingCoupon(['max_uses' => 10])->id;

    // 100 attempts over 10 connections: 100 connections would hit the default Postgres limit.
    $reserved = sumOfParallelRuns(10, static function () use ($couponId): int {
        $coupon = Coupon::query()->findOrFail($couponId);
        $reserved = 0;

        for ($attempt = 0; $attempt < 10; $attempt++) {
            try {
                app(CouponService::class)->reserve($coupon, static fn (): bool => true);
                $reserved++;
            } catch (ValidationException) {
                // No uses left.
            }
        }

        return $reserved;
    });

    expect($reserved)->toBe(10)
        ->and(Coupon::query()->findOrFail($couponId)->used_count)->toBe(10);
});

it('gives the coupon use back once when an order is abandoned in parallel', function () {
    $coupon = billingCoupon(['max_uses' => 10]);
    DB::table('coupons')->where('id', $coupon->id)->update(['used_count' => 5]);
    $orderId = billingOrder(['coupon_id' => $coupon->id])->id;

    $abandoned = sumOfParallelRuns(
        5,
        static fn (): int => (int) app(OrderService::class)->abandon($orderId, OrderStatusEnum::EXPIRED),
    );

    expect($abandoned)->toBe(1)
        ->and($coupon->refresh()->used_count)->toBe(4);
});
