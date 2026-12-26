<?php

declare(strict_types=1);

use App\Modules\Billing\DTO\Order\OrderPaidDTO;
use App\Modules\Billing\DTO\Order\OrderPaidItemDTO;
use App\Modules\Billing\DTO\Order\OrderRefundedDTO;
use App\Modules\Billing\Enums\OrderStatusEnum;
use App\Modules\Billing\Events\OrderPaidEvent;
use App\Modules\Billing\Events\OrderRefundedEvent;
use App\Modules\Billing\Models\Order;
use App\Modules\Billing\Models\OrderItem;
use App\Modules\Enrollment\Contracts\EnrollmentContract;
use App\Modules\Enrollment\Enums\EnrollmentSourceEnum;
use App\Modules\Enrollment\Events\EnrollmentCreatedEvent;
use App\Modules\Enrollment\Events\EnrollmentRevokedEvent;
use App\Modules\Enrollment\Listeners\GrantAccessListener;
use App\Modules\Enrollment\Listeners\RevokeAccessListener;
use App\Modules\Enrollment\Models\Enrollment;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

use function Pest\Laravel\freezeSecond;
use function Pest\Laravel\travel;

/**
 * Tells the other modules that the order was paid an hour ago. The test queue is sync, so the listeners run at once.
 */
function announcePayment(Order $order, OrderItem ...$items): void
{
    event(new OrderPaidEvent(new OrderPaidDTO(
        orderId: $order->id,
        userId: $order->user_id,
        paidAt: now()->subHour()->toDateTimeImmutable(),
        items: paidItemDTOs($order, ...$items),
    )));
}

function announceRefund(Order $order, OrderItem ...$items): void
{
    event(new OrderRefundedEvent(new OrderRefundedDTO(
        refundId: 1,
        orderId: $order->id,
        userId: $order->user_id,
        items: paidItemDTOs($order, ...$items),
    )));
}

/**
 * @return list<OrderPaidItemDTO>
 */
function paidItemDTOs(Order $order, OrderItem ...$items): array
{
    return array_values(array_map(
        static fn (OrderItem $item): OrderPaidItemDTO => $item->toPaidItemDTO($order->currency),
        $items,
    ));
}

/**
 * A later order of the same buyer for the same course.
 */
function boughtAgain(Order $order, OrderItem $item): OrderItem
{
    return billingOrderItem(
        billingOrder(['user_id' => $order->user_id], OrderStatusEnum::SUCCESS),
        ['course_id' => $item->course_id, 'course_version_id' => $item->course_version_id],
    );
}

function enrollmentOf(OrderItem $item): Enrollment
{
    return Enrollment::query()->where('order_item_id', $item->id)->sole();
}

it('opens the course when Stripe confirms the payment', function () {
    freezeSecond();
    $order = billingOrder();
    $order->checkout_id = 'cs_1';
    $order->save();
    $item = billingOrderItem($order);

    postWebhook(json_encode(stripeCheckoutEvent($order), JSON_THROW_ON_ERROR))->assertOk();

    $enrollment = Enrollment::query()->sole();
    expect($enrollment->user_id)->toBe($order->user_id)
        ->and($enrollment->course_id)->toBe($item->course_id)
        ->and($enrollment->course_version_id)->toBe($item->course_version_id)
        ->and($enrollment->source)->toBe(EnrollmentSourceEnum::PURCHASE)
        ->and($enrollment->order_item_id)->toBe($item->id)
        ->and($enrollment->enrolled_at->equalTo(now()))->toBeTrue()
        ->and($enrollment->revoked_at)->toBeNull();
});

it('opens every course of the order from the time of the payment', function () {
    freezeSecond();
    Event::fake([EnrollmentCreatedEvent::class]);
    $order = billingOrder(status: OrderStatusEnum::SUCCESS);
    [$first, $second] = [billingOrderItem($order), billingOrderItem($order)];

    announcePayment($order, $first, $second);

    expect(enrollmentOf($first)->enrolled_at->equalTo(now()->subHour()))->toBeTrue()
        ->and(enrollmentOf($second)->revoked_at)->toBeNull();
    Event::assertDispatchedTimes(EnrollmentCreatedEvent::class, 2);
    Event::assertDispatched(EnrollmentCreatedEvent::class, static fn (EnrollmentCreatedEvent $event): bool => $event->enrollmentId === enrollmentOf($first)->id
        && $event->userId === $order->user_id
        && $event->courseId === $first->course_id);
});

it('opens the course once when the payment is announced twice', function () {
    Event::fake([EnrollmentCreatedEvent::class]);
    $order = billingOrder(status: OrderStatusEnum::SUCCESS);
    $item = billingOrderItem($order);

    announcePayment($order, $item);
    announcePayment($order, $item);

    expect(Enrollment::query()->count())->toBe(1)
        ->and(enrollmentOf($item)->revoked_at)->toBeNull();
    Event::assertDispatchedTimes(EnrollmentCreatedEvent::class, 1);
});

it('turns an active free enrollment into the purchase and keeps its start', function () {
    Event::fake([EnrollmentCreatedEvent::class, EnrollmentRevokedEvent::class]);
    $order = billingOrder(status: OrderStatusEnum::SUCCESS);
    $item = billingOrderItem($order);
    $free = enrollment([
        'user_id' => $order->user_id,
        'course_id' => $item->course_id,
        'course_version_id' => billingOrderItem($order)->course_version_id,
        'enrolled_at' => now()->subWeek(),
    ]);

    announcePayment($order, $item);

    $purchase = enrollmentOf($item);
    expect($purchase->id)->toBe($free->id)
        ->and($purchase->source)->toBe(EnrollmentSourceEnum::PURCHASE)
        ->and($purchase->course_version_id)->toBe($item->course_version_id)
        ->and($purchase->enrolled_at->equalTo($free->enrolled_at))->toBeTrue()
        ->and($purchase->revoked_at)->toBeNull();
    Event::assertNotDispatched(EnrollmentCreatedEvent::class);
    Event::assertNotDispatched(EnrollmentRevokedEvent::class);
});

it('counts from the payment when the free enrollment is younger than it', function () {
    freezeSecond();
    $order = billingOrder(status: OrderStatusEnum::SUCCESS);
    $item = billingOrderItem($order);
    enrollment([
        'user_id' => $order->user_id,
        'course_id' => $item->course_id,
        'course_version_id' => $item->course_version_id,
    ]);

    announcePayment($order, $item);

    expect(enrollmentOf($item)->enrolled_at->equalTo(now()->subHour()))->toBeTrue();
});

it('replaces the previous purchase when the event about its refund is late', function () {
    Event::fake([EnrollmentCreatedEvent::class, EnrollmentRevokedEvent::class]);
    $order = billingOrder(status: OrderStatusEnum::REFUNDED);
    $refunded = billingOrderItem($order);
    announcePayment($order, $refunded);
    $current = boughtAgain($order, $refunded);

    announcePayment($order, $current);
    announceRefund($order, $refunded);

    expect(enrollmentOf($refunded)->revoked_at)->not->toBeNull()
        ->and(enrollmentOf($current)->revoked_at)->toBeNull();
    Event::assertDispatchedTimes(EnrollmentCreatedEvent::class, 2);
    Event::assertDispatchedTimes(EnrollmentRevokedEvent::class, 1);
    Event::assertDispatched(EnrollmentRevokedEvent::class, static fn (EnrollmentRevokedEvent $event): bool => $event->enrollmentId === enrollmentOf($refunded)->id
        && $event->userId === $order->user_id
        && $event->courseId === $refunded->course_id);
});

it('stores a late payment as revoked when the course has been bought again since', function () {
    $order = billingOrder(status: OrderStatusEnum::REFUNDED);
    $refunded = billingOrderItem($order);
    $current = boughtAgain($order, $refunded);
    announcePayment($order, $current);
    Event::fake([EnrollmentCreatedEvent::class, EnrollmentRevokedEvent::class]);

    announcePayment($order, $refunded);

    expect(enrollmentOf($refunded)->revoked_at)->not->toBeNull()
        ->and(enrollmentOf($current)->revoked_at)->toBeNull();
    Event::assertNotDispatched(EnrollmentCreatedEvent::class);
    Event::assertNotDispatched(EnrollmentRevokedEvent::class);
});

it('closes only the refunded course of the order', function () {
    $order = billingOrder(status: OrderStatusEnum::PARTIALLY_REFUNDED);
    [$refunded, $kept] = [billingOrderItem($order), billingOrderItem($order)];
    announcePayment($order, $refunded, $kept);

    announceRefund($order, $refunded);

    expect(enrollmentOf($refunded)->revoked_at)->not->toBeNull()
        ->and(enrollmentOf($kept)->revoked_at)->toBeNull();
});

it('closes the course once when the refund is announced twice', function () {
    freezeSecond();
    Event::fake([EnrollmentRevokedEvent::class]);
    $order = billingOrder(status: OrderStatusEnum::REFUNDED);
    $item = billingOrderItem($order);
    announcePayment($order, $item);

    announceRefund($order, $item);
    $revokedAt = enrollmentOf($item)->revoked_at;
    travel(1)->hours();
    announceRefund($order, $item);

    expect($revokedAt)->not->toBeNull()
        ->and(enrollmentOf($item)->revoked_at)->toEqual($revokedAt);
    Event::assertDispatchedTimes(EnrollmentRevokedEvent::class, 1);
});

it('does not open the course when the refund comes before the payment', function () {
    Event::fake([EnrollmentCreatedEvent::class, EnrollmentRevokedEvent::class]);
    $order = billingOrder(status: OrderStatusEnum::REFUNDED);
    $item = billingOrderItem($order);

    announceRefund($order, $item);
    announcePayment($order, $item);

    expect(Enrollment::query()->count())->toBe(1)
        ->and(enrollmentOf($item)->revoked_at)->not->toBeNull();
    Event::assertNotDispatched(EnrollmentCreatedEvent::class);
    Event::assertNotDispatched(EnrollmentRevokedEvent::class);
});

it('opens a refunded course again as a new enrollment when it is bought again', function () {
    $order = billingOrder(status: OrderStatusEnum::REFUNDED);
    $refunded = billingOrderItem($order);
    announcePayment($order, $refunded);
    announceRefund($order, $refunded);
    $current = boughtAgain($order, $refunded);

    announcePayment($order, $current);

    expect(enrollmentOf($refunded)->revoked_at)->not->toBeNull()
        ->and(enrollmentOf($current)->revoked_at)->toBeNull();
});

it('queues the listener with growing delays, within the reservation time of the queue', function (string $listener, Closure $announce) {
    $order = billingOrder(status: OrderStatusEnum::SUCCESS);
    $item = billingOrderItem($order);
    Queue::fake([CallQueuedListener::class]);

    $announce($order, $item);

    $job = Queue::pushed(CallQueuedListener::class)->whereInstanceOf(CallQueuedListener::class)->sole();
    expect($job->class)->toBe($listener)
        ->and($job->afterCommit)->toBeFalse()
        ->and($job->tries)->toBe(5)
        ->and($job->backoff)->toBe([10, 60, 300, 900])
        ->and($job->timeout)->toBeLessThan(config()->integer('queue.connections.transactional.retry_after'));
})->with([
    'payment' => [GrantAccessListener::class, announcePayment(...)],
    'refund' => [RevokeAccessListener::class, announceRefund(...)],
]);

it('tells other modules who has access now', function () {
    $free = enrollment();
    $userId = $free->user_id;
    $revoked = enrollment(['user_id' => $userId], isRevoked: true);
    $foreign = enrollment();
    $contract = app(EnrollmentContract::class);

    expect($contract->hasAccess($userId, $free->course_id))->toBeTrue()
        ->and($contract->hasAccess($userId, $revoked->course_id))->toBeFalse()
        ->and($contract->hasAccess($userId, $foreign->course_id))->toBeFalse()
        ->and($contract->hasAccessToAny($userId, [$revoked->course_id, $free->course_id]))->toBeTrue()
        ->and($contract->hasAccessToAny($userId, [$revoked->course_id, $foreign->course_id]))->toBeFalse()
        ->and($contract->hasAccessToAny($userId, []))->toBeFalse();
});
