<?php

declare(strict_types=1);

use App\Modules\Billing\Enums\OrderStatusEnum;
use App\Modules\Billing\Enums\PaymentProviderLogTypeEnum;
use App\Modules\Billing\Enums\RefundReasonEnum;
use App\Modules\Billing\Enums\RefundStatusEnum;
use App\Modules\Billing\Events\OrderRefundedEvent;
use App\Modules\Billing\Exceptions\PaymentProviderException;
use App\Modules\Billing\Jobs\ProcessRefundJob;
use App\Modules\Billing\Models\Order;
use App\Modules\Billing\Models\PaymentProviderLog;
use App\Modules\Billing\Models\Refund;
use App\Modules\Billing\Repositories\OrderRepository;
use App\Modules\Billing\Services\RefundService;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

use function Pest\Laravel\postJson;
use function Pest\Laravel\travel;

use Symfony\Component\HttpFoundation\Response;

/**
 * POST /api/orders/{uuid}/refund as the buyer unless told otherwise.
 *
 * @param  array<string, mixed>  $input
 * @return TestResponse<Response>
 */
function requestRefund(Order $order, array $input = [], ?User $user = null): TestResponse
{
    $headers = bearer(jwtGuard()->login($user ?? User::query()->findOrFail($order->user_id)));
    app('auth')->forgetGuards();

    return postJson("/api/orders/{$order->uuid}/refund", $input, $headers);
}

/**
 * Delivers a Stripe event about the refund and processes it at once.
 */
function deliverRefundEvent(?string $refundUuid, string $status, string $id = 'evt_1', string $type = 'refund.updated'): void
{
    postWebhook(json_encode(['id' => $id, 'object' => 'event', 'type' => $type, 'data' => ['object' => [
        'id' => 're_1',
        'object' => 'refund',
        'status' => $status,
        'metadata' => $refundUuid === null ? [] : ['refund_uuid' => $refundUuid],
    ]]], JSON_THROW_ON_ERROR))->assertOk();
}

/**
 * @return list<int> ids of the order items each event was about, in one list
 */
function refundedItemIds(): array
{
    $ids = [];

    Event::assertDispatched(OrderRefundedEvent::class, static function (OrderRefundedEvent $event) use (&$ids): bool {
        foreach ($event->orderRefundedDTO->items as $itemDTO) {
            $ids[] = $itemDTO->orderItemId;
        }

        return true;
    });

    return $ids;
}

/**
 * A pending refund of a paid order that the provider has accepted.
 */
function acceptedRefund(string $providerRefundId = 're_1'): Refund
{
    $refund = billingRefund(paidOrder("pi_{$providerRefundId}"));
    $refund->provider_refund_id = $providerRefundId;
    $refund->save();

    return $refund;
}

/**
 * An expired order that was paid too late, with a refund the provider has refused.
 */
function closedOrderWithFailedRefund(): Order
{
    $order = billingOrder(status: OrderStatusEnum::EXPIRED);
    $order->payment_id = 'pi_1';
    $order->save();
    billingRefund($order, ['reason' => RefundReasonEnum::CLOSED_ORDER], RefundStatusEnum::FAILED);

    return $order;
}

it('requires a login', function () {
    postJson('/api/orders/'.paidOrder()->uuid.'/refund')->assertUnauthorized();
});

it('returns 404 for an order of another user', function () {
    $gateway = fakePaymentGateway();

    requestRefund(paidOrder(), user: User::factory()->create())->assertNotFound();

    expect($gateway->refundRequests)->toBe([]);
});

it('refunds the whole order and tells the other modules what was given back', function () {
    Event::fake([OrderRefundedEvent::class]);
    $gateway = fakePaymentGateway();
    $order = paidOrder();

    $response = requestRefund($order)->assertCreated();

    $refund = Refund::query()->sole();
    $response->assertExactJson(['data' => [
        'uuid' => $refund->uuid,
        'status' => 'succeeded',
        'amount' => 4498,
        'currency' => 'USD',
        'order_uuid' => $order->uuid,
        'order_status' => 'refunded',
        'created_at' => $refund->created_at->toIso8601String(),
    ]]);

    expect($refund->provider_refund_id)->toBe('re_'.$refund->uuid)
        ->and($refund->reason)->toBe(RefundReasonEnum::BUYER_REQUEST)
        ->and($order->refresh()->status)->toBe(OrderStatusEnum::REFUNDED)
        ->and($gateway->refundRequests)->toHaveCount(1)
        ->and($gateway->refundRequests[0]->refundUuid)->toBe($refund->uuid)
        ->and($gateway->refundRequests[0]->paymentId)->toBe('pi_1')
        ->and($gateway->refundRequests[0]->amount->amount())->toBe(4498)
        ->and(PaymentProviderLog::query()->sole()->type)->toBe(PaymentProviderLogTypeEnum::REFUND_CREATE);

    Event::assertDispatchedTimes(OrderRefundedEvent::class, 1);
    Event::assertDispatched(OrderRefundedEvent::class, static fn (OrderRefundedEvent $event): bool => $event->orderRefundedDTO->refundId === $refund->id
        && $event->orderRefundedDTO->orderId === $order->id
        && $event->orderRefundedDTO->userId === $order->user_id
        && $event->orderRefundedDTO->items[0]->authorShare->amount() === 1799
        && $event->orderRefundedDTO->items[0]->platformFee->amount() === 450);
    expect(refundedItemIds())->toBe($order->items->pluck('id')->all());
});

it('refunds one course and then the rest of the order', function () {
    Event::fake([OrderRefundedEvent::class]);
    fakePaymentGateway();
    $order = paidOrder();
    [$first, $second] = $order->items->all();

    requestRefund($order, ['course_id' => $second->course_id])
        ->assertCreated()
        ->assertJsonPath('data.amount', 2249)
        ->assertJsonPath('data.order_status', 'partially_refunded');

    expect(refundedItemIds())->toBe([$second->id]);

    requestRefund($order)
        ->assertCreated()
        ->assertJsonPath('data.amount', 2249)
        ->assertJsonPath('data.order_status', 'refunded');

    expect(refundedItemIds())->toBe([$second->id, $first->id]);
});

it('gives back an item the coupon made free together with the last paid one', function () {
    Event::fake([OrderRefundedEvent::class]);
    fakePaymentGateway();
    $order = billingOrder(['subtotal' => 4998, 'discount' => 2749, 'total' => 2249], OrderStatusEnum::SUCCESS);
    $order->payment_id = 'pi_1';
    $order->save();
    $paid = billingOrderItem($order);
    $free = billingOrderItem($order, ['discount' => 2499, 'author_share' => 0, 'platform_fee' => 0]);

    requestRefund($order, ['course_id' => $free->course_id])->assertJsonValidationErrorFor('course_id');
    requestRefund($order, ['course_id' => $paid->course_id])->assertJsonPath('data.order_status', 'refunded');

    expect(refundedItemIds())->toBe([$paid->id, $free->id]);
});

it('refuses a refund with 422', function (Closure $arrange, string $field, int|string|null $courseId = 'none') {
    $gateway = fakePaymentGateway();
    $order = paidOrder();
    $arrange($order);

    requestRefund($order, $courseId === 'none' ? [] : ['course_id' => $courseId])->assertUnprocessable()->assertJsonValidationErrorFor($field);

    expect($gateway->refundRequests)->toBe([]);
})->with([
    'not paid yet' => [static fn (Order $order) => $order->forceFill(['status' => OrderStatusEnum::PENDING])->save(), 'order'],
    'already refunded' => [static fn (Order $order) => $order->forceFill(['status' => OrderStatusEnum::REFUNDED])->save(), 'order'],
    'cost nothing' => [static fn (Order $order) => $order->forceFill(['payment_id' => null])->save(), 'order'],
    'paid more than 14 days ago' => [
        static fn (Order $order) => $order->forceFill(['paid_at' => now()->subDays(14)->subMinute()])->save(), 'order',
    ],
    'another refund in progress' => [static fn (Order $order) => billingRefund($order), 'order'],
    'a course of another order' => [static fn (): null => null, 'course_id', 999_999],
    'an empty course id' => [static fn (): null => null, 'course_id', null],
]);

it('refunds on the last day of the window', function () {
    fakePaymentGateway();
    $order = paidOrder();
    $order->paid_at = now()->subDays(14)->addMinute();
    $order->save();

    requestRefund($order)->assertCreated();
});

it('does not refund the same course twice', function () {
    $gateway = fakePaymentGateway();
    $order = paidOrder();
    $input = ['course_id' => $order->items->firstOrFail()->course_id];

    requestRefund($order, $input)->assertCreated();
    requestRefund($order, $input)->assertJsonValidationErrorFor('course_id');

    expect($gateway->refundRequests)->toHaveCount(1);
});

it('answers 502 when the provider refuses, and the buyer can ask again', function () {
    Event::fake([OrderRefundedEvent::class]);
    Exceptions::fake([PaymentProviderException::class]);
    $gateway = fakePaymentGateway();
    $gateway->failure = new PaymentProviderException('No such payment', httpStatus: 400);
    $order = paidOrder();

    requestRefund($order)->assertStatus(502);

    expect(Refund::query()->sole()->status)->toBe(RefundStatusEnum::FAILED)
        ->and($order->refresh()->status)->toBe(OrderStatusEnum::SUCCESS);
    Event::assertNotDispatched(OrderRefundedEvent::class);

    $gateway->failure = null;
    requestRefund($order)->assertCreated()->assertJsonPath('data.order_status', 'refunded');
});

it('keeps the refund pending when the result is unknown, and repeats it with the same key', function (?int $httpStatus) {
    Queue::fake([ProcessRefundJob::class]);
    Exceptions::fake([PaymentProviderException::class]);
    $gateway = fakePaymentGateway();
    $gateway->failure = new PaymentProviderException('Timeout', httpStatus: $httpStatus);
    $order = paidOrder();

    requestRefund($order)
        ->assertCreated()
        ->assertJsonPath('data.status', 'pending')
        ->assertJsonPath('data.order_status', 'success');

    $refund = Refund::query()->sole();
    Queue::assertPushed(ProcessRefundJob::class, static fn (ProcessRefundJob $job): bool => $job->refundId === $refund->id);

    $gateway->failure = null;
    (new ProcessRefundJob($refund->id))->handle(app(RefundService::class));

    expect($refund->refresh()->status)->toBe(RefundStatusEnum::SUCCEEDED)
        ->and($order->refresh()->status)->toBe(OrderStatusEnum::REFUNDED)
        ->and(array_column($gateway->refundRequests, 'refundUuid'))->toBe([$refund->uuid, $refund->uuid]);
})->with(['no answer' => null, 'provider error' => 500, 'our key is wrong' => 401]);

it('does not send a refund the provider has already accepted', function () {
    $gateway = fakePaymentGateway();
    $gateway->refundStatus = RefundStatusEnum::PENDING;
    requestRefund(paidOrder())->assertCreated()->assertJsonPath('data.status', 'pending');

    app(RefundService::class)->submit(Refund::query()->sole()->id);

    expect($gateway->refundRequests)->toHaveCount(1);
});

it('finishes a pending refund when the webhook confirms it, once', function () {
    Event::fake([OrderRefundedEvent::class]);
    $order = paidOrder();
    $refund = billingRefund($order);

    deliverRefundEvent($refund->uuid, 'pending', 'evt_1', 'refund.created');
    expect($order->refresh()->status)->toBe(OrderStatusEnum::SUCCESS);

    deliverRefundEvent($refund->uuid, 'succeeded', 'evt_2');
    deliverRefundEvent($refund->uuid, 'succeeded', 'evt_2');
    deliverRefundEvent($refund->uuid, 'succeeded', 'evt_3');
    // Late and out of order.
    deliverRefundEvent($refund->uuid, 'pending', 'evt_4', 'refund.created');

    expect($refund->refresh()->status)->toBe(RefundStatusEnum::SUCCEEDED)
        ->and($refund->provider_refund_id)->toBe('re_1')
        ->and($order->refresh()->status)->toBe(OrderStatusEnum::REFUNDED);
    Event::assertDispatchedTimes(OrderRefundedEvent::class, 1);
});

it('leaves the order paid when the webhook says the refund has failed', function () {
    Event::fake([OrderRefundedEvent::class]);
    $order = paidOrder();
    $refund = billingRefund($order);

    deliverRefundEvent($refund->uuid, 'failed', type: 'refund.failed');

    expect($refund->refresh()->status)->toBe(RefundStatusEnum::FAILED)
        ->and($order->refresh()->status)->toBe(OrderStatusEnum::SUCCESS);
    Event::assertNotDispatched(OrderRefundedEvent::class);
});

it('logs a refund that the order cannot follow', function (bool $isOurs) {
    $log = Log::spy();
    $order = paidOrder();
    $refund = billingRefund($order, status: RefundStatusEnum::SUCCEEDED);

    // Returned by the bank after it had succeeded, or made in the Stripe dashboard.
    deliverRefundEvent($isOurs ? $refund->uuid : null, 'failed', type: 'refund.failed');

    expect($refund->refresh()->status)->toBe(RefundStatusEnum::SUCCEEDED);
    $log->shouldHaveReceived('error')->once();
})->with(['returned by the bank' => true, 'made outside the application' => false]);

it('gives back the payment of a closed order without reopening it', function () {
    Event::fake([OrderRefundedEvent::class]);
    $gateway = fakePaymentGateway();
    $order = billingOrder(status: OrderStatusEnum::EXPIRED);
    $order->payment_id = 'pi_1';
    $order->save();

    app(RefundService::class)->refundClosedOrder($order);

    expect(Refund::query()->sole()->status)->toBe(RefundStatusEnum::SUCCEEDED)
        ->and($gateway->refundRequests[0]->amount->amount())->toBe(4498)
        ->and($order->refresh()->status)->toBe(OrderStatusEnum::EXPIRED);
    Event::assertNotDispatched(OrderRefundedEvent::class);
});

it('lets a refunded course be bought again, but not the ones that were kept', function () {
    fakePaymentGateway();
    $order = paidOrder();
    [$refunded, $kept] = $order->items->all();

    requestRefund($order, ['course_id' => $refunded->course_id])->assertCreated();

    $repository = app(OrderRepository::class);
    expect($repository->hasBoughtAny($order->user_id, [$refunded->course_id]))->toBeFalse()
        ->and($repository->hasBoughtAny($order->user_id, [$kept->course_id]))->toBeTrue();
});

it('queues an unsent refund again with billing:reconcile, once until its attempts are over', function () {
    fakePaymentGateway();
    $unsent = billingRefund(paidOrder());
    $accepted = billingRefund(paidOrder('pi_2'));
    $accepted->provider_refund_id = 're_2';
    $accepted->save();
    Queue::fake([ProcessRefundJob::class]);

    travel(29)->minutes();
    Artisan::call('billing:reconcile');
    Queue::assertNothingPushed();

    travel(2)->minutes();
    Artisan::call('billing:reconcile');
    Artisan::call('billing:reconcile');

    Queue::assertPushedTimes(ProcessRefundJob::class, 1);
    Queue::assertPushed(ProcessRefundJob::class, static fn (ProcessRefundJob $job): bool => $job->refundId === $unsent->id);
});

it('does not repeat a refund after the provider has forgotten its key', function () {
    $gateway = fakePaymentGateway();
    $log = Log::spy();
    $refund = billingRefund(paidOrder());

    travel(24)->hours();
    app(RefundService::class)->submit($refund->id);

    expect($gateway->refundRequests)->toBe([])
        ->and($refund->refresh()->status)->toBe(RefundStatusEnum::PENDING);
    $log->shouldHaveReceived('error')->once();
});

it('finishes an accepted refund with billing:reconcile when its webhook was lost', function (
    RefundStatusEnum $answer,
    OrderStatusEnum $orderStatus,
    int $announced,
) {
    Event::fake([OrderRefundedEvent::class]);
    $gateway = fakePaymentGateway();
    $gateway->refundStatus = $answer;
    $refund = acceptedRefund();

    travel(31)->minutes();
    Artisan::call('billing:reconcile');
    Artisan::call('billing:reconcile');

    expect($refund->refresh()->status)->toBe($answer)
        ->and($refund->order->status)->toBe($orderStatus)
        ->and($gateway->readRefunds)->toBe(['re_1'])
        ->and($gateway->refundRequests)->toBe([])
        ->and(PaymentProviderLog::query()->sole()->type)->toBe(PaymentProviderLogTypeEnum::REFUND_GET);
    Event::assertDispatchedTimes(OrderRefundedEvent::class, $announced);
})->with([
    'succeeded' => [RefundStatusEnum::SUCCEEDED, OrderStatusEnum::REFUNDED, 1],
    'failed' => [RefundStatusEnum::FAILED, OrderStatusEnum::SUCCESS, 0],
    // Asked again later, not on every run.
    'still pending' => [RefundStatusEnum::PENDING, OrderStatusEnum::SUCCESS, 0],
]);

it('does not ask about an accepted refund while its webhook may still come', function () {
    $gateway = fakePaymentGateway();
    acceptedRefund();

    travel(29)->minutes();
    Artisan::call('billing:reconcile');

    expect($gateway->readRefunds)->toBe([]);
});

it('asks about the other refunds when the provider refuses one, and stops when it does not answer', function (
    ?int $httpStatus,
    int $asked,
) {
    Exceptions::fake([PaymentProviderException::class]);
    $gateway = fakePaymentGateway();
    acceptedRefund('re_1');
    acceptedRefund('re_2');
    $gateway->failure = new PaymentProviderException('No.', httpStatus: $httpStatus);

    travel(31)->minutes();
    Artisan::call('billing:reconcile');

    expect($gateway->readRefunds)->toHaveCount($asked);
    Exceptions::assertReportedCount($asked);
})->with(['refused' => [400, 2], 'no answer' => [null, 1]]);

it('gives back the payment of a closed order again a day after the provider refused, with a new key', function () {
    $gateway = fakePaymentGateway();
    $order = closedOrderWithFailedRefund();
    $failed = Refund::query()->sole();

    travel(23)->hours();
    Artisan::call('billing:reconcile');
    expect($gateway->refundRequests)->toBe([]);

    travel(2)->hours();
    Artisan::call('billing:reconcile');
    travel(2)->days();
    Artisan::call('billing:reconcile');

    $refund = Refund::query()->whereKeyNot($failed->id)->sole();
    expect($refund->status)->toBe(RefundStatusEnum::SUCCEEDED)
        ->and($refund->reason)->toBe(RefundReasonEnum::CLOSED_ORDER)
        ->and($refund->amount)->toBe(4498)
        ->and(array_column($gateway->refundRequests, 'refundUuid'))->toBe([$refund->uuid])
        ->and($refund->uuid)->not->toBe($failed->uuid)
        ->and($failed->refresh()->status)->toBe(RefundStatusEnum::FAILED)
        ->and($order->refresh()->status)->toBe(OrderStatusEnum::EXPIRED);
});

it('stops after five refused attempts to give back the payment of a closed order', function () {
    // The attempts are counted here, the provider's answer is set by hand.
    Queue::fake([ProcessRefundJob::class]);
    fakePaymentGateway();
    closedOrderWithFailedRefund();

    for ($day = 0; $day < 7; $day++) {
        travel(25)->hours();
        Artisan::call('billing:reconcile');
        Refund::query()->where('status', RefundStatusEnum::PENDING)->update(['status' => RefundStatusEnum::FAILED]);
    }

    expect(Refund::query()->count())->toBe(5);
});

it('does not repeat a failed refund the buyer asked for', function () {
    $gateway = fakePaymentGateway();
    billingRefund(paidOrder(), status: RefundStatusEnum::FAILED);

    travel(25)->hours();
    Artisan::call('billing:reconcile');

    expect($gateway->refundRequests)->toBe([]);
});
