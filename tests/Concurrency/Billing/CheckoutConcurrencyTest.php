<?php

declare(strict_types=1);

use App\Modules\Billing\DTO\Order\CheckoutDTO;
use App\Modules\Billing\Enums\OrderStatusEnum;
use App\Modules\Billing\Enums\PaymentProviderEnum;
use App\Modules\Billing\Events\OrderPaidEvent;
use App\Modules\Billing\Exceptions\CheckoutConflictException;
use App\Modules\Billing\Models\Order;
use App\Modules\Billing\Sdk\Stripe\StripeSdk;
use App\Modules\Billing\Services\CheckoutService;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Tests\Fakes\FakePaymentGateway;

it('leaves one payable order and one coupon use after parallel checkouts of one buyer', function () {
    $coupon = billingCoupon(['code' => 'TEN', 'max_uses' => 1]);
    $userId = User::factory()->create()->id;
    $courseId = sellableCourse()->id;

    $completed = sumOfParallelRuns(8, static function () use ($userId, $courseId): int {
        app()->instance(StripeSdk::class, new FakePaymentGateway);

        try {
            app(CheckoutService::class)->checkout(new CheckoutDTO($userId, [$courseId], 'TEN', PaymentProviderEnum::STRIPE));
        } catch (CheckoutConflictException|ValidationException) {
            return 0;
        }

        return 1;
    });

    $pending = Order::query()->where('user_id', $userId)->where('status', OrderStatusEnum::PENDING)->get();

    expect($completed)->toBeGreaterThanOrEqual(1)
        ->and($pending)->toHaveCount(1)
        ->and($pending->sole()->checkout_id)->not->toBeNull()
        ->and($coupon->refresh()->used_count)->toBe(1);
});

it('sells a course once when free checkouts run in parallel', function () {
    billingCoupon(['code' => 'FREEA', 'value' => 100]);
    billingCoupon(['code' => 'FREEB', 'value' => 100]);
    $userId = User::factory()->create()->id;
    $courseId = sellableCourse()->id;

    // Different coupons, so only the "already bought" check can stop the second order.
    $sold = sumOfParallelRuns(8, static function () use ($userId, $courseId): int {
        $sold = 0;
        Event::listen(OrderPaidEvent::class, static function () use (&$sold): void {
            $sold++;
        });

        try {
            app(CheckoutService::class)->checkout(new CheckoutDTO(
                $userId,
                [$courseId],
                getmypid() % 2 === 0 ? 'FREEA' : 'FREEB',
                PaymentProviderEnum::STRIPE,
            ));
        } catch (CheckoutConflictException|ValidationException) {
            // Refused: the course is already bought.
        }

        return $sold;
    });

    expect($sold)->toBe(1)
        ->and(Order::query()->where('user_id', $userId)->where('status', OrderStatusEnum::SUCCESS)->count())->toBe(1);
});
