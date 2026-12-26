<?php

declare(strict_types=1);

use App\Modules\Billing\Enums\CheckoutSessionStatusEnum;
use App\Modules\Billing\Enums\OrderStatusEnum;
use App\Modules\Billing\Enums\RefundStatusEnum;
use App\Modules\Billing\Events\OrderPaidEvent;
use App\Modules\Billing\Exceptions\PaymentProviderException;
use App\Modules\Billing\Models\Order;
use App\Modules\Billing\Models\PaymentProviderLog;
use App\Modules\Billing\Sdk\DTO\RefundResponseDTO;
use App\Modules\Billing\Services\OrderService;
use App\Modules\Billing\Services\RefundService;
use App\Modules\Catalog\Enums\Course\CourseStatusEnum;
use App\Modules\Catalog\Models\Course;
use App\Modules\Enrollment\Models\Enrollment;
use App\Modules\Identity\Models\User;
use App\Shared\Enums\CurrencyEnum;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;

use function Pest\Laravel\freezeSecond;
use function Pest\Laravel\postJson;

use Symfony\Component\HttpFoundation\Response;

/**
 * POST /api/checkout as $buyer.
 *
 * @param  list<Course>|Closure(User): list<Course>  $courses
 * @param  array<string, mixed>  $input
 * @return TestResponse<Response>
 */
function checkout(User $buyer, array|Closure $courses, array $input = []): TestResponse
{
    $courses = $courses instanceof Closure ? $courses($buyer) : $courses;
    $headers = bearer(jwtGuard()->login($buyer));
    app('auth')->forgetGuards();

    return postJson('/api/checkout', ['course_ids' => array_column($courses, 'id'), ...$input], $headers);
}

function onlyOrderOf(User $buyer): Order
{
    return Order::query()->where('user_id', $buyer->id)->sole();
}

it('requires a login', function () {
    postJson('/api/checkout', ['course_ids' => [1]])->assertUnauthorized();
});

it('creates a pending order with its items and returns the payment page', function () {
    freezeSecond();
    config(['app.frontend_url' => 'https://front.test/']);
    $gateway = fakePaymentGateway();
    $buyer = User::factory()->create();
    $first = sellableCourse(['title' => 'PHP', 'price' => 1999]);
    $second = sellableCourse(['title' => 'SQL', 'price' => 1001]);
    $coupon = billingCoupon(['code' => 'TEN', 'value' => 10]);

    $response = checkout($buyer, [$second, $first], ['coupon_code' => 'ten']);

    $order = onlyOrderOf($buyer);
    $response->assertCreated()->assertExactJson(['data' => [
        'order_uuid' => $order->uuid,
        'status' => 'pending',
        'checkout_url' => "https://pay.test/cs_{$order->uuid}",
    ]]);

    expect($order->status)->toBe(OrderStatusEnum::PENDING)
        ->and($order->checkout_id)->toBe("cs_{$order->uuid}")
        ->and([$order->subtotal, $order->discount, $order->total])->toBe([3000, 300, 2700])
        ->and($order->coupon_id)->toBe($coupon->id)
        ->and($coupon->refresh()->used_count)->toBe(1);

    $items = $order->items->sortBy('id')->values();

    expect($items->pluck('course_id')->all())->toBe([$second->id, $first->id])
        ->and($items->pluck('course_version_id')->all())->toBe([$second->published_version_id, $first->published_version_id])
        ->and($items->pluck('author_id')->all())->toBe([$second->user_id, $first->user_id])
        // 20% of 2700, the rest goes to the authors.
        ->and($items->sum('platform_fee'))->toBe(540)
        ->and($items->sum('author_share'))->toBe(2160);

    $request = $gateway->checkoutRequests[0];

    expect($request->orderUuid)->toBe($order->uuid)
        ->and(array_column($request->lineItems, 'title'))->toBe(['SQL', 'PHP'])
        ->and(array_sum(array_map(static fn ($item): int => $item->price->amount(), $request->lineItems)))->toBe(2700)
        ->and($request->successUrl)->toBe("https://front.test/orders/{$order->uuid}?checkout=success")
        ->and($request->cancelUrl)->toBe("https://front.test/orders/{$order->uuid}?checkout=canceled")
        ->and($request->expiresAt->getTimestamp())->toBe(now()->addMinutes(30)->getTimestamp());
});

it('ignores prices sent by the client', function () {
    fakePaymentGateway();
    $buyer = User::factory()->create();

    checkout($buyer, [sellableCourse(['price' => 2499])], ['total' => 1, 'price' => 1])->assertCreated();

    expect(onlyOrderOf($buyer)->total)->toBe(2499);
});

it('refuses courses that cannot be bought', function (Closure $courses, string $message) {
    $gateway = fakePaymentGateway();
    $buyer = User::factory()->create();

    checkout($buyer, $courses)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['course_ids' => $message]);

    expect(Order::query()->where('status', OrderStatusEnum::PENDING)->exists())->toBeFalse()
        ->and($gateway->checkoutRequests)->toBe([]);
})->with([
    'draft' => [fn (): array => [sellableCourse(status: CourseStatusEnum::DRAFT)], 'is not available'],
    'archived' => [fn (): array => [sellableCourse(status: CourseStatusEnum::ARCHIVED)], 'is not available'],
    'free' => [fn (): array => [sellableCourse(['price' => 0])], 'is free'],
    'own' => [fn (User $buyer): array => [sellableCourse(['user_id' => $buyer->id])], 'is your own'],
    'two currencies' => [
        fn (): array => [sellableCourse(), sellableCourse(['currency' => CurrencyEnum::EUR])],
        'the same currency',
    ],
    'below the provider minimum' => [fn (): array => [sellableCourse(['price' => 49])], 'at least $0.50'],
    'above the provider maximum' => [
        fn (): array => [sellableCourse(['price' => 99_999_999]), sellableCourse(['price' => 1])],
        'at most $999999.99',
    ],
    'more than the database can store' => [
        fn (): array => [sellableCourse(['price' => 2_000_000_000]), sellableCourse(['price' => 2_000_000_000])],
        'at most $999999.99',
    ],
]);

it('refuses a course that does not exist', function () {
    fakePaymentGateway();
    $course = sellableCourse();
    $course->delete();

    checkout(User::factory()->create(), [$course])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['course_ids' => 'is not available']);
});

it('accepts a total equal to a limit of the provider', function (int $price) {
    fakePaymentGateway();

    checkout(User::factory()->create(), [sellableCourse(['price' => $price])])->assertCreated();
})->with(['minimum' => 50, 'maximum' => 99_999_999]);

it('refuses a course the buyer already has', function (OrderStatusEnum $status) {
    fakePaymentGateway();
    $buyer = User::factory()->create();
    $course = sellableCourse();
    billingOrderItem(billingOrder(['user_id' => $buyer->id], $status), ['course_id' => $course->id]);

    checkout($buyer, [sellableCourse(), $course])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['course_ids' => 'already bought']);
})->with([OrderStatusEnum::SUCCESS, OrderStatusEnum::PARTIALLY_REFUNDED]);

it('sells a course again after a full refund or an unpaid order', function (OrderStatusEnum $status) {
    fakePaymentGateway();
    $buyer = User::factory()->create();
    $course = sellableCourse();
    billingOrderItem(billingOrder(['user_id' => $buyer->id], $status), ['course_id' => $course->id]);

    checkout($buyer, [$course])->assertCreated();
})->with([OrderStatusEnum::REFUNDED, OrderStatusEnum::EXPIRED]);

it('does not mind that someone else bought the course', function () {
    fakePaymentGateway();
    $course = sellableCourse();
    billingOrderItem(billingOrder(status: OrderStatusEnum::SUCCESS), ['course_id' => $course->id]);

    checkout(User::factory()->create(), [$course])->assertCreated();
});

it('refuses a course the buyer enrolled in while it was free', function () {
    fakePaymentGateway();
    $buyer = User::factory()->create();
    $course = sellableCourse();
    enrollment(['user_id' => $buyer->id, 'course_id' => $course->id]);

    checkout($buyer, [sellableCourse(), $course])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['course_ids' => 'You already have access to one of these courses.']);

    expect(Order::query()->count())->toBe(0);
});

it('does not mind access to another course, access of someone else or access that was revoked', function () {
    fakePaymentGateway();
    $buyer = User::factory()->create();
    $course = sellableCourse();
    enrollment(['user_id' => $buyer->id]);
    enrollment(['course_id' => $course->id]);
    enrollment(['user_id' => $buyer->id, 'course_id' => $course->id], isRevoked: true);

    checkout($buyer, [$course])->assertCreated();
});

it('refuses a paid course while its access is still waiting in the queue', function () {
    useRealTransactionalQueue();
    fakePaymentGateway();
    $buyer = User::factory()->create();
    $course = sellableCourse();
    $order = billingOrder(['user_id' => $buyer->id]);
    billingOrderItem($order, ['course_id' => $course->id, 'course_version_id' => $course->published_version_id]);
    app(OrderService::class)->markAsPaid($order->id);

    expect(Enrollment::query()->count())->toBe(0);
    checkout($buyer, [$course])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['course_ids' => 'You have already bought one of these courses.']);
});

it('sells a refunded course again as soon as the queue has closed the access', function () {
    useRealTransactionalQueue();
    fakePaymentGateway();
    $buyer = User::factory()->create();
    $course = sellableCourse();
    $order = billingOrder(['user_id' => $buyer->id]);
    billingOrderItem($order, ['course_id' => $course->id, 'course_version_id' => $course->published_version_id]);
    app(OrderService::class)->markAsPaid($order->id);
    runWorker();
    app(RefundService::class)->applyWebhook(new RefundResponseDTO(
        id: 're_1',
        status: RefundStatusEnum::SUCCEEDED,
        httpStatus: null,
        refundUuid: billingRefund($order)->uuid,
    ));

    checkout($buyer, [$course])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['course_ids' => 'You already have access to one of these courses.']);

    runWorker();

    checkout($buyer, [$course])->assertCreated();
});

it('refuses an unusable coupon', function () {
    fakePaymentGateway();

    checkout(User::factory()->create(), [sellableCourse()], ['coupon_code' => 'NOPE'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('coupon_code');

    expect(Order::query()->count())->toBe(0);
});

it('completes an order that a coupon made free without the provider', function () {
    Event::fake([OrderPaidEvent::class]);
    $gateway = fakePaymentGateway();
    $buyer = User::factory()->create();
    $course = sellableCourse(['price' => 2499]);
    $coupon = billingCoupon(['code' => 'FREE', 'value' => 100]);

    $response = checkout($buyer, [$course], ['coupon_code' => 'FREE']);

    $order = onlyOrderOf($buyer);
    $response->assertCreated()
        ->assertExactJson(['data' => ['order_uuid' => $order->uuid, 'status' => 'success', 'checkout_url' => null]]);

    expect($order->status)->toBe(OrderStatusEnum::SUCCESS)
        ->and($order->paid_at)->not->toBeNull()
        ->and($order->total)->toBe(0)
        ->and($coupon->refresh()->used_count)->toBe(1)
        ->and($gateway->checkoutRequests)->toBe([])
        ->and(PaymentProviderLog::query()->count())->toBe(0);

    Event::assertDispatchedTimes(OrderPaidEvent::class, 1);
    Event::assertDispatched(OrderPaidEvent::class, function (OrderPaidEvent $event) use ($order, $course): bool {
        $item = $order->items->sole();

        return $event->orderPaidDTO->toArray() === [
            'order_id' => $order->id,
            'user_id' => $order->user_id,
            'paid_at' => $order->paid_at?->toAtomString(),
            'items' => [[
                'order_item_id' => $item->id,
                'course_id' => $course->id,
                'course_version_id' => $course->published_version_id,
                'author_id' => $course->user_id,
                'price' => ['amount' => 2499, 'currency' => 'USD'],
                'discount' => ['amount' => 2499, 'currency' => 'USD'],
                'author_share' => ['amount' => 0, 'currency' => 'USD'],
                'platform_fee' => ['amount' => 0, 'currency' => 'USD'],
            ]],
        ];
    });
});

it('does not announce an order that is only waiting for payment', function () {
    Event::fake([OrderPaidEvent::class]);
    fakePaymentGateway();

    checkout(User::factory()->create(), [sellableCourse()])->assertCreated();

    Event::assertNotDispatched(OrderPaidEvent::class);
});

it('replaces the previous unpaid order and lets it give back the last use of the coupon', function () {
    $gateway = fakePaymentGateway();
    $buyer = User::factory()->create();
    $course = sellableCourse();
    $coupon = billingCoupon(['code' => 'ONCE', 'max_uses' => 1]);

    checkout($buyer, [$course], ['coupon_code' => 'ONCE'])->assertCreated();
    $first = onlyOrderOf($buyer);
    checkout($buyer, [$course], ['coupon_code' => 'ONCE'])->assertCreated();

    expect($first->refresh()->status)->toBe(OrderStatusEnum::CANCELED)
        ->and($gateway->sessions["cs_{$first->uuid}"])->toBe(CheckoutSessionStatusEnum::EXPIRED)
        ->and(Order::query()->where('user_id', $buyer->id)->where('status', OrderStatusEnum::PENDING)->count())->toBe(1)
        ->and($coupon->refresh()->used_count)->toBe(1);
});

it('keeps the previous order when the new cart is refused', function () {
    fakePaymentGateway();
    $buyer = User::factory()->create();
    checkout($buyer, [sellableCourse()])->assertCreated();

    checkout($buyer, [sellableCourse(status: CourseStatusEnum::DRAFT)])->assertUnprocessable();

    expect(onlyOrderOf($buyer)->status)->toBe(OrderStatusEnum::PENDING);
});

it('does not cancel a previous order that was paid but not confirmed yet', function () {
    $gateway = fakePaymentGateway();
    $buyer = User::factory()->create();
    checkout($buyer, [sellableCourse()])->assertCreated();
    $order = onlyOrderOf($buyer);
    $gateway->sessions["cs_{$order->uuid}"] = CheckoutSessionStatusEnum::COMPLETE;

    checkout($buyer, [sellableCourse()])->assertConflict();

    expect(onlyOrderOf($buyer)->status)->toBe(OrderStatusEnum::PENDING);
});

it('replaces a previous order whose session has already expired', function () {
    $gateway = fakePaymentGateway();
    $buyer = User::factory()->create();
    checkout($buyer, [sellableCourse()])->assertCreated();
    $order = onlyOrderOf($buyer);
    $gateway->sessions["cs_{$order->uuid}"] = CheckoutSessionStatusEnum::EXPIRED;

    checkout($buyer, [sellableCourse()])->assertCreated();

    expect($order->refresh()->status)->toBe(OrderStatusEnum::CANCELED);
});

it('replaces a previous order whose session the provider does not know', function () {
    $gateway = fakePaymentGateway();
    $buyer = User::factory()->create();
    checkout($buyer, [sellableCourse()])->assertCreated();
    $order = onlyOrderOf($buyer);
    $gateway->unknownSessions = ["cs_{$order->uuid}"];

    checkout($buyer, [sellableCourse()])->assertCreated();

    expect($order->refresh()->status)->toBe(OrderStatusEnum::CANCELED);
});

it('keeps the previous order when its session cannot be closed', function (?int $httpStatus) {
    $gateway = fakePaymentGateway();
    $buyer = User::factory()->create();
    checkout($buyer, [sellableCourse()])->assertCreated();
    $gateway->failure = new PaymentProviderException('Down', httpStatus: $httpStatus);

    checkout($buyer, [sellableCourse()])->assertStatus(502);

    expect(onlyOrderOf($buyer)->status)->toBe(OrderStatusEnum::PENDING);
})->with(['no response' => null, 'server error' => 500]);

it('fails the order and frees the coupon when the provider does not create a session', function () {
    $gateway = fakePaymentGateway();
    $gateway->failure = new PaymentProviderException('Secret details', 'api_error', 500);
    $buyer = User::factory()->create();
    $coupon = billingCoupon(['code' => 'TEN']);

    checkout($buyer, [sellableCourse()], ['coupon_code' => 'TEN'])
        ->assertStatus(502)
        ->assertExactJson(['message' => 'The payment provider is unavailable. Please try again later.']);

    $order = onlyOrderOf($buyer);

    expect($order->status)->toBe(OrderStatusEnum::FAILED)
        ->and($coupon->refresh()->used_count)->toBe(0)
        // The log survives the failure.
        ->and(PaymentProviderLog::query()->where('order_id', $order->id)->value('http_status'))->toBe(500);
});

it('closes a session that a parallel request saved while its order was being canceled', function () {
    $gateway = fakePaymentGateway();
    $buyer = User::factory()->create();
    $previous = billingOrder(['user_id' => $buyer->id]);
    $gateway->sessions['cs_late'] = CheckoutSessionStatusEnum::OPEN;

    Order::updating(static function (Order $order) use ($previous): void {
        if ($order->is($previous)) {
            DB::table('orders')->where('id', $previous->id)->update(['checkout_id' => 'cs_late']);
        }
    });

    checkout($buyer, [sellableCourse()])->assertCreated();

    expect($previous->refresh()->status)->toBe(OrderStatusEnum::CANCELED)
        ->and($gateway->sessions['cs_late'])->toBe(CheckoutSessionStatusEnum::EXPIRED);
});

it('gives no payment page to a checkout that a newer one replaced', function () {
    $gateway = fakePaymentGateway();
    $buyer = User::factory()->create();
    $gateway->whileCreating = static function () use ($buyer): void {
        app(OrderService::class)->abandon(onlyOrderOf($buyer)->id, OrderStatusEnum::CANCELED);
    };

    checkout($buyer, [sellableCourse()])->assertConflict();

    $order = onlyOrderOf($buyer);

    expect($order->checkout_id)->toBeNull()
        ->and($gateway->sessions["cs_{$order->uuid}"])->toBe(CheckoutSessionStatusEnum::EXPIRED);
});

it('answers 409 when a parallel checkout has just created an order', function () {
    fakePaymentGateway();
    $buyer = User::factory()->create();
    $course = sellableCourse();
    $other = null;

    // The parallel order appears after the check for a previous one, right before the insert.
    Order::creating(static function (Order $order) use ($buyer, &$other): void {
        if ($other === null) {
            $other = $order;
            billingOrder(['user_id' => $buyer->id]);
        }
    });

    checkout($buyer, [$course])->assertConflict();

    // The parallel insert of this test shares the transaction, so it is rolled back too.
    expect(Order::query()->where('user_id', $buyer->id)->whereNotNull('checkout_id')->exists())->toBeFalse();
});

it('limits checkouts per user', function () {
    fakePaymentGateway();
    $buyer = User::factory()->create();

    for ($i = 0; $i < 10; $i++) {
        checkout($buyer, [])->assertUnprocessable();
    }

    checkout($buyer, [])->assertTooManyRequests();
    checkout(User::factory()->create(), [])->assertUnprocessable();
});
