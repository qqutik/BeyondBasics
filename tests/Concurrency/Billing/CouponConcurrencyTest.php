<?php

declare(strict_types=1);

use App\Modules\Billing\Enums\OrderStatusEnum;
use App\Modules\Billing\Enums\PaymentProviderEnum;
use App\Modules\Billing\Models\Coupon;
use App\Modules\Billing\Models\Order;
use App\Modules\Billing\Services\CouponAdminService;
use App\Modules\Billing\Services\CouponService;
use App\Modules\Billing\Services\OrderService;
use App\Modules\Identity\Models\User;
use App\Shared\Enums\CurrencyEnum;
use Illuminate\Database\Eloquent\ModelNotFoundException;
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

it('never deletes a coupon under an order that is being created', function () {
    // In every round one half of the workers buys with the coupon and the other half deletes it.
    $couponIds = array_map(static fn (): int => billingCoupon()->id, range(1, 20));
    $userIds = array_map(static fn (): int => User::factory()->create()->id, range(1, 8));
    DB::statement('CREATE SEQUENCE test_worker_numbers');

    try {
        $orders = sumOfParallelRuns(8, static function () use ($couponIds, $userIds): int {
            $worker = DB::scalar("SELECT nextval('test_worker_numbers')");
            $worker = is_numeric($worker) ? (int) $worker : 0;
            $orders = 0;

            foreach ($couponIds as $couponId) {
                try {
                    if ($worker % 2 === 0) {
                        app(CouponAdminService::class)->destroy($couponId);

                        continue;
                    }

                    $coupon = Coupon::query()->findOrFail($couponId);
                    app(CouponService::class)->reserve($coupon, static function () use ($userIds, $worker, $couponId): void {
                        $order = new Order([
                            'provider' => PaymentProviderEnum::STRIPE,
                            'user_id' => $userIds[$worker - 1],
                            'subtotal' => 1000,
                            'discount' => 100,
                            'total' => 900,
                            'currency' => CurrencyEnum::USD,
                            'coupon_id' => $couponId,
                        ]);
                        // Paid at once: a buyer can have only one pending order.
                        $order->status = OrderStatusEnum::SUCCESS;
                        $order->paid_at = now();
                        $order->save();
                    });
                    $orders++;
                } catch (ModelNotFoundException|ValidationException) {
                    // Deleted by another worker, or has orders. Anything else fails the test.
                }
            }

            return $orders;
        });
    } finally {
        DB::statement('DROP SEQUENCE test_worker_numbers');
    }

    expect(Order::query()->count())->toBe($orders)
        ->and((int) Coupon::query()->sum('used_count'))->toBe($orders)
        ->and(Coupon::query()->where('used_count', 0)->count())->toBe(0);
});
