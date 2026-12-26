<?php

declare(strict_types=1);

use App\Modules\Billing\Enums\OrderStatusEnum;
use App\Modules\Billing\Enums\PaymentProviderEnum;
use App\Modules\Billing\Enums\RefundStatusEnum;
use App\Modules\Billing\Models\Order;
use App\Shared\Enums\CurrencyEnum;
use Illuminate\Database\QueryException;

it('creates a pending order with a uuid and Money totals', function () {
    $order = billingOrder()->refresh();

    expect($order->uuid)->toBeUuid()
        ->and($order->provider)->toBe(PaymentProviderEnum::STRIPE)
        ->and($order->status)->toBe(OrderStatusEnum::PENDING)
        ->and($order->isPending())->toBeTrue()
        ->and($order->currency)->toBe(CurrencyEnum::USD)
        ->and($order->total)->toBe(4498)
        ->and($order->subtotalMoney()->amount())->toBe(4998)
        ->and($order->discountMoney()->amount())->toBe(500)
        ->and($order->totalMoney()->format())->toBe('$44.98')
        ->and($order->payment_id)->toBeNull()
        ->and($order->checkout_id)->toBeNull()
        ->and(array_key_exists('id', $order->toArray()))->toBeFalse();
});

it('does not mass-assign status, paid_at or provider ids', function () {
    $order = new Order([
        'status' => 'success',
        'paid_at' => now(),
        'payment_id' => 'pi_test',
        'checkout_id' => 'cs_test',
    ]);

    expect($order->status)->toBe(OrderStatusEnum::PENDING)
        ->and($order->paid_at)->toBeNull()
        ->and($order->payment_id)->toBeNull()
        ->and($order->checkout_id)->toBeNull();
});

it('rejects a total that does not equal subtotal minus discount', function () {
    billingOrder(['total' => 4998]);
})->throws(QueryException::class, 'orders_total_matches');

it('rejects negative amounts', function () {
    billingOrder(['subtotal' => 100, 'discount' => 200, 'total' => -100]);
})->throws(QueryException::class, 'orders_amounts_non_negative');

it('rejects an unknown status', function () {
    $order = billingOrder();

    DB::table('orders')->where('id', $order->id)->update(['status' => 'shipped']);
})->throws(QueryException::class, 'orders_status_valid');

it('rejects a paid order without paid_at', function () {
    $order = billingOrder();

    DB::table('orders')->where('id', $order->id)->update(['status' => 'success', 'paid_at' => null]);
})->throws(QueryException::class, 'orders_paid_at_when_paid');

it('allows only one pending order per user', function () {
    $first = billingOrder();

    billingOrder(['user_id' => $first->user_id]);
})->throws(QueryException::class, 'orders_one_pending_per_user');

it('allows a new pending order once the previous one is no longer pending', function () {
    $first = billingOrder(status: OrderStatusEnum::CANCELED);
    billingOrder(['user_id' => $first->user_id], OrderStatusEnum::SUCCESS);

    $next = billingOrder(['user_id' => $first->user_id]);

    expect($next->exists)->toBeTrue()
        ->and(Order::query()->where('user_id', $first->user_id)->count())->toBe(3);
});

it('counts a coupon once per user while it is held or used', function (OrderStatusEnum $previous) {
    $couponId = billingCoupon()->id;
    $first = billingOrder(['coupon_id' => $couponId], $previous);

    // The second order is not pending, so it cannot trip orders_one_pending_per_user instead of the coupon index.
    billingOrder(['user_id' => $first->user_id, 'coupon_id' => $couponId], OrderStatusEnum::SUCCESS);
})->with([
    'pending' => OrderStatusEnum::PENDING,
    'success' => OrderStatusEnum::SUCCESS,
    'refunded' => OrderStatusEnum::REFUNDED,
])->throws(QueryException::class, 'orders_coupon_once_per_user');

it('releases the coupon when the order was abandoned', function (OrderStatusEnum $previous) {
    $couponId = billingCoupon()->id;
    $first = billingOrder(['coupon_id' => $couponId], $previous);

    $next = billingOrder(['user_id' => $first->user_id, 'coupon_id' => $couponId]);

    expect($next->exists)->toBeTrue();
})->with([
    'failed' => OrderStatusEnum::FAILED,
    'expired' => OrderStatusEnum::EXPIRED,
    'canceled' => OrderStatusEnum::CANCELED,
]);

it('lets different users use the same coupon', function () {
    $couponId = billingCoupon()->id;
    billingOrder(['coupon_id' => $couponId]);
    $other = billingOrder(['coupon_id' => $couponId]);

    expect($other->exists)->toBeTrue();
});

it('keeps provider ids unique per provider', function (string $column) {
    $first = billingOrder(status: OrderStatusEnum::SUCCESS);
    $first->{$column} = 'same_id';
    $first->save();

    $second = billingOrder(status: OrderStatusEnum::SUCCESS);
    $second->{$column} = 'same_id';
    $second->save();
})->with(['payment_id', 'checkout_id'])->throws(QueryException::class, 'unique');

it('lets many orders wait for their provider ids', function () {
    billingOrder(status: OrderStatusEnum::FAILED);
    billingOrder(status: OrderStatusEnum::FAILED);

    expect(Order::query()->whereNull('payment_id')->whereNull('checkout_id')->count())->toBe(2);
});

it('rejects negative item amounts', function (int $price, int $discount, int $authorShare, int $platformFee) {
    billingOrderItem(billingOrder(), [
        'price' => $price, 'discount' => $discount, 'author_share' => $authorShare, 'platform_fee' => $platformFee,
    ]);
})->with([
    'price' => [-100, 0, -100, 0],
    'discount' => [100, -100, 200, 0],
    'author share' => [100, 0, -100, 200],
    'platform fee' => [100, 0, 200, -100],
])->throws(QueryException::class, 'order_items_amounts_non_negative');

it('rejects item shares that do not add up to the paid amount', function () {
    billingOrderItem(billingOrder(), ['price' => 1000, 'discount' => 0, 'author_share' => 800, 'platform_fee' => 199]);
})->throws(QueryException::class, 'order_items_shares_match');

it('rejects the same course twice in one order', function () {
    $order = billingOrder();
    $item = billingOrderItem($order);

    billingOrderItem($order, ['course_id' => $item->course_id]);
})->throws(QueryException::class, 'order_items_order_id_course_id_unique');

it('allows the same course in different orders', function () {
    $item = billingOrderItem(billingOrder());

    $other = billingOrderItem(billingOrder(), ['course_id' => $item->course_id]);

    expect($other->exists)->toBeTrue();
});

it('does not let a record used by an order item be hard-deleted', function (string $table, string $column) {
    $item = billingOrderItem(billingOrder());

    DB::table($table)->where('id', $item->getAttribute($column))->delete();
})->with([
    'order' => ['orders', 'order_id'],
    'course version' => ['course_versions', 'course_version_id'],
])->throws(QueryException::class, 'order_items_');

it('keeps the billing tables reversible', function () {
    // enrollments point to order_items, so they have to go first.
    $paths = ['app/Modules/Billing/Database/Migrations', 'app/Modules/Enrollment/Database/Migrations'];

    Artisan::call('migrate:rollback', ['--path' => $paths]);

    expect(Schema::hasTable('orders'))->toBeFalse()
        ->and(Schema::hasTable('order_items'))->toBeFalse()
        ->and(Schema::hasTable('payment_provider_logs'))->toBeFalse()
        ->and(Schema::hasTable('webhook_events'))->toBeFalse()
        ->and(Schema::hasTable('refunds'))->toBeFalse();

    Artisan::call('migrate', ['--path' => $paths]);

    expect(Schema::hasTable('orders'))->toBeTrue()
        ->and(Schema::hasTable('order_items'))->toBeTrue()
        ->and(Schema::hasTable('payment_provider_logs'))->toBeTrue()
        ->and(Schema::hasTable('webhook_events'))->toBeTrue()
        ->and(Schema::hasTable('refunds'))->toBeTrue();
});

it('can drop the index of unprocessed webhook events and create it again', function () {
    $path = 'app/Modules/Billing/Database/Migrations/2026_12_25_170000_add_unprocessed_index_to_webhook_events_table.php';

    Artisan::call('migrate:rollback', ['--path' => $path]);
    expect(Schema::hasIndex('webhook_events', 'webhook_events_unprocessed'))->toBeFalse();

    Artisan::call('migrate', ['--path' => $path]);
    expect(Schema::hasIndex('webhook_events', 'webhook_events_unprocessed'))->toBeTrue();
});

it('rejects a refund with an invalid amount or status', function (string $column, int|string $value, string $constraint) {
    $refund = billingRefund(billingOrder(status: OrderStatusEnum::SUCCESS));

    expect(static fn (): int => DB::table('refunds')->where('id', $refund->id)->update([$column => $value]))
        ->toThrow(QueryException::class, $constraint);
})->with([
    'nothing' => ['amount', 0, 'refunds_amount_positive'],
    'unknown status' => ['status', 'lost', 'refunds_status_valid'],
]);

it('allows only one unfinished refund per order', function () {
    $order = billingOrder(status: OrderStatusEnum::SUCCESS);
    billingRefund($order, status: RefundStatusEnum::SUCCEEDED);
    billingRefund($order);

    billingRefund($order);
})->throws(QueryException::class, 'refunds_one_pending_per_order');

it('refunds an item once, but lets a failed refund be repeated', function () {
    $order = billingOrder(status: OrderStatusEnum::SUCCESS);
    $itemId = billingOrderItem($order)->id;
    billingRefund($order, ['order_item_id' => $itemId], RefundStatusEnum::FAILED);
    billingRefund($order, ['order_item_id' => $itemId], RefundStatusEnum::SUCCEEDED);

    billingRefund($order, ['order_item_id' => $itemId]);
})->throws(QueryException::class, 'refunds_item_once');
