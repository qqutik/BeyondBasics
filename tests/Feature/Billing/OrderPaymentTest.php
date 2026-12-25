<?php

declare(strict_types=1);

use App\Modules\Billing\Enums\OrderStatusEnum;
use App\Modules\Billing\Enums\RefundReasonEnum;
use App\Modules\Billing\Events\OrderPaidEvent;
use App\Modules\Billing\Events\PaymentFailedEvent;
use App\Modules\Billing\Jobs\ProcessRefundJob;
use App\Modules\Billing\Models\Order;
use App\Modules\Billing\Models\Refund;
use App\Modules\Billing\Models\WebhookEvent;
use App\Modules\Billing\Services\CouponService;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

use function Pest\Laravel\freezeSecond;

/**
 * A saved order whose payment session is known.
 */
function orderWithSession(OrderStatusEnum $status = OrderStatusEnum::PENDING, ?int $couponId = null): Order
{
    $order = billingOrder(['coupon_id' => $couponId], $status);
    $order->checkout_id = 'cs_1';
    $order->save();

    return $order;
}

/**
 * Delivers the event and processes it at once (the test queue is sync).
 *
 * @param  array<string, mixed>  $session
 */
function deliverStripeEvent(
    Order $order,
    string $type = 'checkout.session.completed',
    array $session = [],
    string $id = 'evt_1',
): void {
    postWebhook(json_encode(stripeCheckoutEvent($order, $type, $session, $id), JSON_THROW_ON_ERROR))->assertOk();

    expect(WebhookEvent::query()->where('event_id', $id)->sole()->isProcessed())->toBeTrue();
}

it('completes a paid order and tells the other modules what was bought', function () {
    Event::fake([OrderPaidEvent::class, PaymentFailedEvent::class]);
    freezeSecond();
    $order = orderWithSession();
    $item = billingOrderItem($order);

    deliverStripeEvent($order);

    expect($order->refresh()->status)->toBe(OrderStatusEnum::SUCCESS)
        ->and($order->payment_id)->toBe('pi_1')
        ->and($order->paid_at?->equalTo(now()))->toBeTrue();

    Event::assertDispatchedTimes(OrderPaidEvent::class, 1);
    Event::assertDispatched(OrderPaidEvent::class, static fn (OrderPaidEvent $event): bool => $event->orderPaidDTO->orderId === $order->id
        && $event->orderPaidDTO->userId === $order->user_id
        && array_column($event->orderPaidDTO->items, 'orderItemId') === [$item->id]);
    Event::assertNotDispatched(PaymentFailedEvent::class);
});

it('announces a payment once when Stripe reports it twice', function (string $secondId) {
    Event::fake([OrderPaidEvent::class]);
    $order = orderWithSession();

    deliverStripeEvent($order);
    deliverStripeEvent($order, id: $secondId);

    Event::assertDispatchedTimes(OrderPaidEvent::class, 1);
})->with(['the same event' => 'evt_1', 'another event' => 'evt_2']);

it('finds the order by its uuid while the session id is not saved yet', function () {
    $order = billingOrder();

    deliverStripeEvent($order, session: ['id' => 'cs_new']);

    expect($order->refresh()->status)->toBe(OrderStatusEnum::SUCCESS)
        ->and($order->checkout_id)->toBe('cs_new');
});

it('expires an unpaid order, frees its coupon and tells the other modules', function () {
    Event::fake([PaymentFailedEvent::class]);
    $coupon = billingCoupon();
    $order = app(CouponService::class)->reserve($coupon, static fn (): Order => orderWithSession(couponId: $coupon->id));

    deliverStripeEvent($order, 'checkout.session.expired');

    expect($order->refresh()->status)->toBe(OrderStatusEnum::EXPIRED)
        ->and($coupon->refresh()->used_count)->toBe(0);
    Event::assertDispatchedTimes(PaymentFailedEvent::class, 1);
    Event::assertDispatched(PaymentFailedEvent::class, static fn (PaymentFailedEvent $event): bool => $event->orderId === $order->id
        && $event->userId === $order->user_id);
});

it('ignores an expired session of an order that is already paid', function () {
    Event::fake([PaymentFailedEvent::class]);
    $order = orderWithSession();

    deliverStripeEvent($order);
    deliverStripeEvent($order, 'checkout.session.expired', id: 'evt_2');

    expect($order->refresh()->status)->toBe(OrderStatusEnum::SUCCESS);
    Event::assertNotDispatched(PaymentFailedEvent::class);
});

it('does not complete a closed order but gives the payment back, once', function (OrderStatusEnum $status) {
    Event::fake([OrderPaidEvent::class]);
    Queue::fake([ProcessRefundJob::class]);
    $order = orderWithSession($status);

    deliverStripeEvent($order);
    deliverStripeEvent($order, id: 'evt_2');

    expect($order->refresh()->status)->toBe($status)
        ->and($order->payment_id)->toBe('pi_1')
        ->and($order->paid_at)->toBeNull();
    Event::assertNotDispatched(OrderPaidEvent::class);

    $refund = Refund::query()->sole();
    expect($refund->order_id)->toBe($order->id)
        ->and($refund->amount)->toBe($order->total)
        ->and($refund->reason)->toBe(RefundReasonEnum::CLOSED_ORDER);
    Queue::assertPushedTimes(ProcessRefundJob::class, 1);
    Queue::assertPushed(ProcessRefundJob::class, static fn (ProcessRefundJob $job): bool => $job->refundId === $refund->id);
})->with([
    'canceled' => OrderStatusEnum::CANCELED,
    'expired' => OrderStatusEnum::EXPIRED,
]);

it('does not complete an order that was paid with a wrong amount', function (int $amount, string $currency) {
    Event::fake([OrderPaidEvent::class]);
    $log = Log::spy();
    $order = orderWithSession();

    deliverStripeEvent($order, session: ['amount_total' => $amount, 'currency' => $currency]);

    expect($order->refresh()->status)->toBe(OrderStatusEnum::PENDING)
        ->and($order->payment_id)->toBe('pi_1');
    Event::assertNotDispatched(OrderPaidEvent::class);
    $log->shouldHaveReceived('error')->once();
})->with([
    'less than the total' => [4497, 'usd'],
    'another currency' => [4498, 'eur'],
    'unsupported currency' => [4498, 'jpy'],
]);

it('leaves a pending order alone when an event does not finish its payment', function (string $type) {
    Event::fake([OrderPaidEvent::class, PaymentFailedEvent::class]);
    $order = orderWithSession();

    deliverStripeEvent($order, $type, ['payment_status' => 'unpaid']);

    expect($order->refresh()->status)->toBe(OrderStatusEnum::PENDING)
        ->and($order->payment_id)->toBeNull();
    Event::assertNotDispatched(OrderPaidEvent::class);
    Event::assertNotDispatched(PaymentFailedEvent::class);
})->with([
    'completed but not paid' => 'checkout.session.completed',
    'declined card' => 'payment_intent.payment_failed',
]);

it('logs a paid session that belongs to none of our orders', function () {
    $log = Log::spy();
    $order = orderWithSession();

    deliverStripeEvent($order, session: ['id' => 'cs_other', 'client_reference_id' => 'not-a-uuid']);

    expect($order->refresh()->status)->toBe(OrderStatusEnum::PENDING);
    $log->shouldHaveReceived('error')->once();
});

it('changes and announces nothing when processing fails, and a repeated delivery completes the order', function () {
    Event::fake([OrderPaidEvent::class]);
    $order = orderWithSession();
    $body = json_encode(stripeCheckoutEvent($order), JSON_THROW_ON_ERROR);

    // The last write of the transaction: by now the order is updated and the event is waiting for the commit.
    $attempts = 0;
    WebhookEvent::updated(static function () use (&$attempts): void {
        if (++$attempts === 1) {
            throw new RuntimeException('The worker has failed.');
        }
    });
    postWebhook($body)->assertInternalServerError();

    expect($order->refresh()->status)->toBe(OrderStatusEnum::PENDING)
        ->and($order->payment_id)->toBeNull();

    postWebhook($body)->assertOk();

    expect($order->refresh()->status)->toBe(OrderStatusEnum::SUCCESS);
    Event::assertDispatchedTimes(OrderPaidEvent::class, 1);
});
