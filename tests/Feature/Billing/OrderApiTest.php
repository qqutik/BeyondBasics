<?php

declare(strict_types=1);

use App\Modules\Billing\Enums\OrderStatusEnum;
use App\Modules\Billing\Models\Order;
use App\Modules\Billing\Models\OrderItem;
use App\Modules\Catalog\Models\Course;
use App\Modules\Identity\Models\User;
use App\Shared\Enums\CurrencyEnum;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

use function Pest\Laravel\getJson;

/**
 * @return array{0: User, 1: array{Authorization: string}} the buyer and their auth header
 */
function orderBuyer(): array
{
    $buyer = User::factory()->create();

    return [$buyer, bearer(apiLogin($buyer->email)['access_token'])];
}

/**
 * An order of $buyer created at the given moment.
 */
function orderAt(User $buyer, string $createdAt, OrderStatusEnum $status = OrderStatusEnum::SUCCESS, CurrencyEnum $currency = CurrencyEnum::USD): Order
{
    $order = billingOrder(['user_id' => $buyer->id, 'currency' => $currency], $status);
    $order->created_at = Carbon::parse($createdAt);
    $order->save();

    return $order;
}

it('requires a login', function () {
    getJson('/api/orders')->assertUnauthorized();
    getJson('/api/orders/'.billingOrder()->uuid)->assertUnauthorized();
});

it('lists only own orders, newest first', function () {
    [$buyer, $headers] = orderBuyer();
    $old = orderAt($buyer, '2026-12-01 10:00');
    $new = orderAt($buyer, '2026-12-05 10:00');
    billingOrder();

    getJson('/api/orders', $headers)
        ->assertOk()
        ->assertJsonPath('data.*.uuid', [$new->uuid, $old->uuid]);
});

it('filters orders', function (string $query, string $expected) {
    [$buyer, $headers] = orderBuyer();
    $orders = [
        'paid' => orderAt($buyer, '2026-12-01 00:00'),
        'failed' => orderAt($buyer, '2026-12-05 23:59', OrderStatusEnum::FAILED),
        'uah' => orderAt($buyer, '2026-12-10 12:00', OrderStatusEnum::SUCCESS, CurrencyEnum::UAH),
    ];

    getJson('/api/orders?'.$query, $headers)
        ->assertOk()
        ->assertJsonPath('data.*.uuid', array_map(
            static fn (string $key): string => $orders[$key]->uuid,
            explode(',', $expected),
        ));
})->with([
    'no filter keeps every order' => ['', 'uah,failed,paid'],
    'status' => ['status=failed', 'failed'],
    'currency' => ['currency=UAH', 'uah'],
    'from, inclusive' => ['date_from=2026-12-05', 'uah,failed'],
    'to, the whole day' => ['date_to=2026-12-05', 'failed,paid'],
    'range' => ['date_from=2026-12-02&date_to=2026-12-09', 'failed'],
]);

it('rejects bad list parameters', function (string $query, string $field) {
    [, $headers] = orderBuyer();

    getJson('/api/orders?'.$query, $headers)->assertUnprocessable()->assertJsonValidationErrors([$field]);
})->with([
    'unknown status' => ['status=paid', 'status'],
    'unknown currency' => ['currency=GBP', 'currency'],
    'range the wrong way round' => ['date_from=2026-12-05&date_to=2026-12-01', 'date_to'],
]);

it('takes the page size limit from the config', function () {
    config(['billing.pagination.max_per_page' => 2]);
    [, $headers] = orderBuyer();

    getJson('/api/orders?per_page=2', $headers)->assertOk()->assertJsonPath('meta.per_page', 2);
    getJson('/api/orders?per_page=3', $headers)->assertUnprocessable()->assertJsonValidationErrors(['per_page']);
});

it('shows an own order with its items, without internal ids and platform fees', function () {
    [$buyer, $headers] = orderBuyer();
    $order = orderAt($buyer, '2026-12-01 10:00');
    $courses = [
        Course::query()->findOrFail(billingOrderItem($order)->course_id),
        Course::query()->findOrFail(billingOrderItem($order)->course_id),
    ];

    getJson('/api/orders/'.$order->uuid, $headers)
        ->assertOk()
        ->assertExactJson(['data' => [
            'uuid' => $order->uuid,
            'status' => 'success',
            'provider' => 'stripe',
            'total' => 4498,
            'subtotal' => 4998,
            'discount' => 500,
            'currency' => 'USD',
            'paid_at' => $order->paid_at?->toIso8601String(),
            'created_at' => $order->created_at->toIso8601String(),
            'items' => array_map(static fn (Course $course): array => [
                'course_id' => $course->id,
                'course' => ['uuid' => $course->uuid, 'slug' => $course->slug, 'title' => 'Bought course'],
                'price' => 2499,
                'discount' => 250,
            ], $courses),
        ]]);
});

it('keeps an item whose course was deleted from the catalog', function () {
    [$buyer, $headers] = orderBuyer();
    $order = orderAt($buyer, '2026-12-01 10:00');
    $courseId = billingOrderItem($order)->course_id;
    Course::query()->findOrFail($courseId)->delete();

    getJson('/api/orders/'.$order->uuid, $headers)
        ->assertOk()
        ->assertJsonPath('data.items', [['course_id' => $courseId, 'course' => null, 'price' => 2499, 'discount' => 250]]);
});

it('loads the order page with the same number of queries for any number of items', function () {
    [$buyer, $headers] = orderBuyer();
    $small = orderAt($buyer, '2026-12-01 10:00');
    billingOrderItem($small);
    $large = orderAt($buyer, '2026-12-02 10:00');
    array_map(static fn (): OrderItem => billingOrderItem($large), range(1, 3));

    $countQueries = static function (Order $order) use ($headers): int {
        // Both requests start without a cached user, otherwise only the first one would query it.
        app('auth')->forgetGuards();
        DB::flushQueryLog();
        DB::enableQueryLog();
        getJson('/api/orders/'.$order->uuid, $headers)->assertOk();

        return count(DB::getQueryLog());
    };

    expect($countQueries($large))->toBe($countQueries($small));
});

it('does not include items in the list', function () {
    [$buyer, $headers] = orderBuyer();
    billingOrderItem(orderAt($buyer, '2026-12-01 10:00'));

    getJson('/api/orders', $headers)->assertOk()->assertJsonMissingPath('data.0.items');
});

it('returns no paid_at for an unpaid order', function () {
    [$buyer, $headers] = orderBuyer();
    $order = billingOrder(['user_id' => $buyer->id]);

    getJson('/api/orders/'.$order->uuid, $headers)
        ->assertOk()
        ->assertJsonPath('data.status', 'pending')
        ->assertJsonPath('data.paid_at', null);
});

it('answers 404 for another buyer\'s, unknown or malformed uuid', function () {
    [, $headers] = orderBuyer();

    getJson('/api/orders/'.billingOrder()->uuid, $headers)->assertNotFound();
    getJson('/api/orders/00000000-0000-0000-0000-000000000000', $headers)->assertNotFound();
    getJson('/api/orders/1', $headers)->assertNotFound();
});
