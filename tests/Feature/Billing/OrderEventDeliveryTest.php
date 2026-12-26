<?php

declare(strict_types=1);

use App\Modules\Billing\DTO\Order\OrderPaidDTO;
use App\Modules\Billing\DTO\Order\OrderRefundedDTO;
use App\Modules\Billing\Enums\OrderStatusEnum;
use App\Modules\Billing\Events\OrderPaidEvent;
use App\Modules\Billing\Events\OrderRefundedEvent;
use App\Modules\Billing\Models\Coupon;
use App\Modules\Billing\Models\Order;
use App\Modules\Billing\Models\WebhookEvent;
use App\Modules\Enrollment\Listeners\GrantAccessListener;
use App\Modules\Enrollment\Listeners\RevokeAccessListener;
use App\Modules\Enrollment\Models\Enrollment;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

use function Pest\Laravel\postJson;

/**
 * The jobs go to the jobs table, like outside the tests, and wait there for a worker.
 */
function useRealTransactionalQueue(): void
{
    config(['queue.connections.transactional.driver' => 'database']);
}

/**
 * @return list<string> classes of the listeners waiting in the jobs table
 */
function waitingListeners(): array
{
    $listeners = [];

    foreach (DB::table('jobs')->orderBy('id')->pluck('payload') as $payload) {
        $job = is_string($payload) ? json_decode($payload, true, flags: JSON_THROW_ON_ERROR) : null;
        $listeners[] = is_array($job) && is_string($job['displayName'] ?? null) ? $job['displayName'] : 'unknown';
    }

    return $listeners;
}

/**
 * Stripe confirms the payment of a pending order.
 *
 * @return int status of the response
 */
function payOrder(): int
{
    $order = billingOrder();
    billingOrderItem($order);

    return postWebhook(json_encode(stripeCheckoutEvent($order), JSON_THROW_ON_ERROR))->getStatusCode();
}

/**
 * A checkout with a coupon that covers the whole price and can be used once.
 *
 * @return int status of the response
 */
function takeFreeOrder(): int
{
    $course = sellableCourse();
    billingCoupon(['code' => 'FREE', 'value' => 100, 'max_uses' => 1]);
    $headers = bearer(jwtGuard()->login(User::factory()->create()));
    app('auth')->forgetGuards();

    return postJson('/api/checkout', ['course_ids' => [$course->id], 'coupon_code' => 'FREE'], $headers)->getStatusCode();
}

/**
 * Stripe confirms the refund of a whole order.
 *
 * @return int status of the response
 */
function refundOrder(?Order $order = null): int
{
    $refund = billingRefund($order ?? paidOrder());

    return postWebhook(json_encode(['id' => 'evt_refund', 'object' => 'event', 'type' => 'refund.updated', 'data' => ['object' => [
        'id' => 're_1',
        'object' => 'refund',
        'status' => 'succeeded',
        'metadata' => ['refund_uuid' => $refund->uuid],
    ]]], JSON_THROW_ON_ERROR))->getStatusCode();
}

/**
 * Marking the webhook event as processed is the last write of its transaction, after the order event.
 */
function failOnProcessedWebhook(): void
{
    WebhookEvent::updated(static fn () => throw new RuntimeException('The worker has failed.'));
}

/**
 * The use of the coupon is taken after the order, and by then there is none left.
 */
function useUpCouponMeanwhile(): void
{
    Order::updated(static fn () => Coupon::query()->update(['used_count' => 1]));
}

function runWorker(): void
{
    // The usual worker of the default connection: it reads the same table and queue.
    Artisan::call('queue:work', ['connection' => 'database', '--stop-when-empty' => true]);
}

it('keeps the job of the listener when the process dies right after the commit', function (Closure $changeOrder, OrderStatusEnum $statusEnum, string $listener) {
    useRealTransactionalQueue();
    // Registered before the event is dispatched, so nothing that waits for the commit gets its turn after it.
    Order::updated(static function (Order $order): void {
        if ($order->wasChanged('status')) {
            DB::afterCommit(static fn () => throw new RuntimeException('The process has died.'));
        }
    });

    $status = $changeOrder();

    expect($status)->toBe(500)
        ->and(Order::query()->sole()->status)->toBe($statusEnum)
        ->and(waitingListeners())->toBe([$listener]);
})->with([
    'payment' => [payOrder(...), OrderStatusEnum::SUCCESS, GrantAccessListener::class],
    'order made free by a coupon' => [takeFreeOrder(...), OrderStatusEnum::SUCCESS, GrantAccessListener::class],
    'refund' => [refundOrder(...), OrderStatusEnum::REFUNDED, RevokeAccessListener::class],
]);

it('leaves no job when the change of the order is rolled back', function (Closure $changeOrder, Closure $breakLater, int $status) {
    useRealTransactionalQueue();
    $breakLater();
    $announced = 0;
    Event::listen([OrderPaidEvent::class, OrderRefundedEvent::class], static function () use (&$announced): void {
        $announced++;
    });

    $actualStatus = $changeOrder();

    expect($actualStatus)->toBe($status)
        ->and($announced)->toBe(1)
        ->and(waitingListeners())->toBe([]);
})->with([
    'payment' => [payOrder(...), failOnProcessedWebhook(...), 500],
    'order made free by a coupon' => [takeFreeOrder(...), useUpCouponMeanwhile(...), 422],
    'refund' => [refundOrder(...), failOnProcessedWebhook(...), 500],
]);

it('opens the courses when a worker takes the payment and closes them when it takes the refund', function () {
    useRealTransactionalQueue();

    expect(payOrder())->toBe(200)
        ->and(Enrollment::query()->count())->toBe(0);

    runWorker();
    $enrollment = Enrollment::query()->sole();
    expect($enrollment->revoked_at)->toBeNull()
        ->and(waitingListeners())->toBe([]);

    expect(refundOrder(Order::query()->sole()))->toBe(200)
        ->and($enrollment->refresh()->revoked_at)->toBeNull();

    runWorker();
    expect($enrollment->refresh()->revoked_at)->not->toBeNull()
        ->and(waitingListeners())->toBe([]);
});

// The rule for events that must not be lost (RULES.md, section 5). A synchronous listener, one that waits for the commit
// or one on another connection leaves no row in the jobs table while the transaction is still open.
it('writes the job of every listener inside the transaction', function (object $event) {
    useRealTransactionalQueue();
    $listeners = array_map(
        static fn (mixed $listener): string => is_string($listener) ? $listener : get_debug_type($listener),
        Arr::wrap(Event::getRawListeners()[$event::class] ?? []),
    );

    $waiting = DB::transaction(static function () use ($event): array {
        event($event);

        return waitingListeners();
    });

    expect($listeners)->not->toBeEmpty()
        ->and($waiting)->toEqualCanonicalizing($listeners);
})->with([
    'payment' => fn (): OrderPaidEvent => new OrderPaidEvent(
        new OrderPaidDTO(orderId: 1, userId: 1, paidAt: new DateTimeImmutable, items: []),
    ),
    'refund' => fn (): OrderRefundedEvent => new OrderRefundedEvent(
        new OrderRefundedDTO(refundId: 1, orderId: 1, userId: 1, items: []),
    ),
]);
