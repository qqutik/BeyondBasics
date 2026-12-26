<?php

declare(strict_types=1);

use App\Modules\Billing\Enums\CheckoutSessionStatusEnum;
use App\Modules\Billing\Enums\OrderStatusEnum;
use App\Modules\Billing\Enums\PaymentProviderEnum;
use App\Modules\Billing\Events\OrderPaidEvent;
use App\Modules\Billing\Exceptions\PaymentProviderException;
use App\Modules\Billing\Jobs\ProcessWebhookJob;
use App\Modules\Billing\Models\Order;
use App\Modules\Billing\Models\WebhookEvent;
use App\Modules\Billing\Repositories\WebhookEventRepository;
use App\Modules\Billing\Sdk\DTO\WebhookEventDTO;
use App\Modules\Billing\Services\CouponService;
use App\Modules\Billing\Services\OrderService;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;

use function Pest\Laravel\travel;

/**
 * A pending order with an open payment page, created the given time ago.
 *
 * @param  array<string, mixed>  $attributes
 */
function agedOrder(int $minutes = 46, ?string $checkoutId = 'cs_1', array $attributes = []): Order
{
    $order = billingOrder($attributes);
    $order->checkout_id = $checkoutId;
    $order->created_at = now()->subMinutes($minutes);
    $order->save();

    return $order;
}

function unprocessedWebhookEvent(string $id = 'evt_1'): WebhookEvent
{
    return app(WebhookEventRepository::class)
        ->storeOnce(PaymentProviderEnum::STRIPE, new WebhookEventDTO(id: $id, type: 'x', payload: []));
}

function reconcilePayments(): void
{
    expect(Artisan::call('billing:reconcile'))->toBe(0);
}

it('expires an unpaid order whose webhook was lost and frees its coupon', function (CheckoutSessionStatusEnum $session) {
    $gateway = fakePaymentGateway();
    $gateway->sessions['cs_1'] = $session;
    $coupon = billingCoupon();
    $order = app(CouponService::class)
        ->reserve($coupon, static fn (): Order => agedOrder(attributes: ['coupon_id' => $coupon->id]));

    reconcilePayments();

    expect($order->refresh()->status)->toBe(OrderStatusEnum::EXPIRED)
        ->and($coupon->refresh()->used_count)->toBe(0)
        // Nobody can pay for the expired order anymore.
        ->and($gateway->sessions['cs_1'])->toBe(CheckoutSessionStatusEnum::EXPIRED);
})->with([
    'the session has expired' => CheckoutSessionStatusEnum::EXPIRED,
    'the session is still open' => CheckoutSessionStatusEnum::OPEN,
]);

it('expires an order whose session the provider does not know', function () {
    Exceptions::fake([PaymentProviderException::class]);
    $gateway = fakePaymentGateway();
    $gateway->unknownSessions = ['cs_1'];
    $order = agedOrder();

    reconcilePayments();

    expect($order->refresh()->status)->toBe(OrderStatusEnum::EXPIRED);
    Exceptions::assertNothingReported();
});

it('completes a paid order whose webhook was lost, once', function () {
    Event::fake([OrderPaidEvent::class]);
    $gateway = fakePaymentGateway();
    $order = agedOrder();
    $gateway->pay('cs_1', $order->totalMoney());

    reconcilePayments();
    reconcilePayments();

    expect($order->refresh()->status)->toBe(OrderStatusEnum::SUCCESS)
        ->and($order->payment_id)->toBe('pi_cs_1');
    Event::assertDispatchedTimes(OrderPaidEvent::class, 1);
});

it('expires an order that never got a payment session', function () {
    fakePaymentGateway();
    $order = agedOrder(checkoutId: null);

    reconcilePayments();

    expect($order->refresh()->status)->toBe(OrderStatusEnum::EXPIRED);
});

it('leaves an order alone while its webhook may still come', function () {
    $gateway = fakePaymentGateway();
    $gateway->sessions['cs_1'] = CheckoutSessionStatusEnum::EXPIRED;
    $order = agedOrder(minutes: 44);

    reconcilePayments();

    expect($order->refresh()->status)->toBe(OrderStatusEnum::PENDING);
});

it('does not expire an order that was paid with a wrong amount', function () {
    $gateway = fakePaymentGateway();
    $gateway->sessions['cs_1'] = CheckoutSessionStatusEnum::EXPIRED;
    $order = agedOrder();
    $order->payment_id = 'pi_1';
    $order->save();

    reconcilePayments();

    expect($order->refresh()->status)->toBe(OrderStatusEnum::PENDING);
});

it('keeps the order paid when the webhook arrives while the provider is being asked', function () {
    $gateway = fakePaymentGateway();
    $gateway->sessions['cs_1'] = CheckoutSessionStatusEnum::EXPIRED;
    $order = agedOrder();
    $gateway->whileReading = static fn (): bool => app(OrderService::class)->markAsPaid($order->id);

    reconcilePayments();

    expect($order->refresh()->status)->toBe(OrderStatusEnum::SUCCESS);
});

it('checks the other orders when the provider refuses one, and stops when it does not answer', function (
    ?int $httpStatus,
    OrderStatusEnum $expected,
) {
    Exceptions::fake([PaymentProviderException::class]);
    $gateway = fakePaymentGateway();
    $first = agedOrder(checkoutId: 'cs_1');
    $second = agedOrder(checkoutId: 'cs_2');
    $gateway->whileReading = static function (string $id) use ($httpStatus): void {
        if ($id === 'cs_1') {
            throw new PaymentProviderException('No.', httpStatus: $httpStatus);
        }
    };

    reconcilePayments();

    expect($first->refresh()->status)->toBe(OrderStatusEnum::PENDING)
        ->and($second->refresh()->status)->toBe($expected);
    Exceptions::assertReportedCount(1);
})->with([
    'refused' => [400, OrderStatusEnum::EXPIRED],
    'no answer' => [null, OrderStatusEnum::PENDING],
]);

it('queues a stuck webhook event again, once until its attempts are over', function () {
    fakePaymentGateway();
    $webhookEvent = unprocessedWebhookEvent();
    Queue::fake([ProcessWebhookJob::class]);

    travel(29)->minutes();
    reconcilePayments();
    Queue::assertNothingPushed();

    travel(2)->minutes();
    reconcilePayments();
    reconcilePayments();
    Queue::assertPushedTimes(ProcessWebhookJob::class, 1);
    Queue::assertPushed(ProcessWebhookJob::class, static fn (ProcessWebhookJob $job): bool => $job->webhookEventId === $webhookEvent->id);

    travel(31)->minutes();
    reconcilePayments();
    Queue::assertPushedTimes(ProcessWebhookJob::class, 2);
});

it('does not queue a processed webhook event', function () {
    fakePaymentGateway();
    app(WebhookEventRepository::class)->markAsProcessed(unprocessedWebhookEvent());
    Queue::fake([ProcessWebhookJob::class]);

    travel(1)->days();
    reconcilePayments();

    Queue::assertNothingPushed();
});

it('is scheduled every five minutes without overlapping', function () {
    $events = array_values(array_filter(
        app(Schedule::class)->events(),
        static fn (ScheduledEvent $event): bool => str_contains((string) $event->command, 'billing:reconcile'),
    ));

    expect($events)->toHaveCount(1)
        ->and($events[0]->expression)->toBe('*/5 * * * *')
        ->and($events[0]->withoutOverlapping)->toBeTrue();
});
