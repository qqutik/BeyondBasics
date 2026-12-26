<?php

declare(strict_types=1);

use App\Modules\Billing\DTO\Order\RefundDTO;
use App\Modules\Billing\Enums\OrderStatusEnum;
use App\Modules\Billing\Enums\RefundReasonEnum;
use App\Modules\Billing\Enums\RefundStatusEnum;
use App\Modules\Billing\Events\OrderRefundedEvent;
use App\Modules\Billing\Models\Refund;
use App\Modules\Billing\Sdk\Stripe\StripeSdk;
use App\Modules\Billing\Services\RefundService;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Tests\Fakes\FakePaymentGateway;

it('gives the money back once when the buyer asks several times at the same moment', function () {
    $order = paidOrder();
    [$userId, $uuid] = [$order->user_id, $order->uuid];

    $sent = sumOfParallelRuns(8, static function () use ($userId, $uuid): int {
        // Not fakePaymentGateway(): a new process does not load tests/Pest.php.
        $gateway = new FakePaymentGateway;
        app()->instance(StripeSdk::class, $gateway);

        try {
            app(RefundService::class)->request(new RefundDTO($userId, $uuid, courseId: null));
        } catch (ValidationException) {
            // The others are refused, not broken.
        }

        return count($gateway->refundRequests);
    });

    expect($sent)->toBe(1)
        ->and(Refund::query()->sole()->status)->toBe(RefundStatusEnum::SUCCEEDED)
        ->and($order->refresh()->status)->toBe(OrderStatusEnum::REFUNDED);
});

it('announces a refund once when several answers about it are applied at the same moment', function () {
    $order = paidOrder();
    $refundId = billingRefund($order)->id;

    $announced = sumOfParallelRuns(8, static function () use ($refundId): int {
        app()->instance(StripeSdk::class, new FakePaymentGateway);
        $announced = 0;
        Event::listen(OrderRefundedEvent::class, static function () use (&$announced): void {
            $announced++;
        });

        app(RefundService::class)->submit($refundId);

        return $announced;
    });

    expect($announced)->toBe(1)
        ->and($order->refresh()->status)->toBe(OrderStatusEnum::REFUNDED);
});

it('repeats the refund of a closed order once when several runs retry it at the same moment', function () {
    $order = billingOrder(status: OrderStatusEnum::EXPIRED);
    $order->payment_id = 'pi_1';
    $order->save();
    $failedId = billingRefund($order, ['reason' => RefundReasonEnum::CLOSED_ORDER], RefundStatusEnum::FAILED)->id;

    $retried = sumOfParallelRuns(8, static function () use ($failedId): int {
        app()->instance(StripeSdk::class, new FakePaymentGateway);

        return (int) app(RefundService::class)->retryClosedOrder(Refund::query()->findOrFail($failedId));
    });

    expect($retried)->toBe(1)
        ->and(Refund::query()->where('order_id', $order->id)->count())->toBe(2);
});
