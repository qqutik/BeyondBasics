<?php

declare(strict_types=1);

use App\Modules\Billing\Enums\CouponTypeEnum;
use App\Modules\Billing\Enums\OrderStatusEnum;
use App\Modules\Billing\Models\Order;
use App\Modules\Billing\Services\CouponService;
use App\Modules\Identity\Models\User;
use App\Shared\Enums\CurrencyEnum;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

use function Pest\Laravel\freezeTime;

const COUPON_NOT_ACTIVE = 'The coupon does not exist or is not active.';
const COUPON_NOT_FOR_COURSES = 'The coupon does not apply to the selected courses.';
const COUPON_ALREADY_USED = 'You have already used this coupon.';
const COUPON_USED_UP = 'The coupon has no uses left.';

it('finds a coupon that covers at least one of the courses', function () {
    $author = User::factory()->create();
    $coupon = billingCoupon(['user_id' => $author->id]);

    $found = app(CouponService::class)->findUsableByCode(
        $coupon->code,
        [pricedCourse(1, 1000, authorId: $author->id), pricedCourse(2, 1000, authorId: $author->id + 1)],
        $author->id + 1,
    );

    expect($found->id)->toBe($coupon->id)
        ->and($found->used_count)->toBe(0);
});

it('refuses an unknown code', function () {
    app(CouponService::class)->findUsableByCode('NOSUCHCODE', [pricedCourse(1, 1000)], 1);
})->throws(ValidationException::class, COUPON_NOT_ACTIVE);

it('refuses a coupon outside its validity window', function (int $validFrom, int $expiresAt) {
    freezeTime();
    $coupon = billingCoupon(['valid_from' => now()->addDays($validFrom), 'expires_at' => now()->addDays($expiresAt)]);

    app(CouponService::class)->findUsableByCode($coupon->code, [pricedCourse(1, 1000)], 1);
})->with([
    'not started' => [1, 2],
    'expired' => [-2, -1],
])->throws(ValidationException::class, COUPON_NOT_ACTIVE);

it('refuses a coupon of another author', function () {
    $author = User::factory()->create();
    $coupon = billingCoupon(['user_id' => $author->id]);

    app(CouponService::class)->findUsableByCode($coupon->code, [pricedCourse(1, 1000, authorId: $author->id + 1)], 1);
})->throws(ValidationException::class, COUPON_NOT_FOR_COURSES);

it('refuses a fixed coupon in another currency', function () {
    $coupon = billingCoupon(['type' => CouponTypeEnum::FIXED, 'value' => 500, 'currency' => CurrencyEnum::EUR]);

    app(CouponService::class)->findUsableByCode($coupon->code, [pricedCourse(1, 1000)], 1);
})->throws(ValidationException::class, 'The coupon is for another currency.');

it('refuses a coupon the user has paid with, even after a refund', function (OrderStatusEnum $statusEnum) {
    $coupon = billingCoupon();
    $order = billingOrder(['coupon_id' => $coupon->id], $statusEnum);

    app(CouponService::class)->findUsableByCode($coupon->code, [pricedCourse(1, 1000)], $order->user_id);
})->with([
    'success' => OrderStatusEnum::SUCCESS,
    'partially refunded' => OrderStatusEnum::PARTIALLY_REFUNDED,
    'refunded' => OrderStatusEnum::REFUNDED,
])->throws(ValidationException::class, COUPON_ALREADY_USED);

it('allows a coupon from an unpaid order or an order of another user', function () {
    $coupon = billingCoupon();
    $order = billingOrder(['coupon_id' => $coupon->id], OrderStatusEnum::EXPIRED);
    billingOrder(['user_id' => $order->user_id, 'coupon_id' => $coupon->id]);
    billingOrder(['coupon_id' => $coupon->id], OrderStatusEnum::SUCCESS);

    $found = app(CouponService::class)->findUsableByCode($coupon->code, [pricedCourse(1, 1000)], $order->user_id);

    expect($found->id)->toBe($coupon->id);
});

it('refuses a coupon without uses left', function () {
    $coupon = billingCoupon(['max_uses' => 1]);
    DB::table('coupons')->where('id', $coupon->id)->update(['used_count' => 1]);

    app(CouponService::class)->findUsableByCode($coupon->code, [pricedCourse(1, 1000)], 1);
})->throws(ValidationException::class, COUPON_USED_UP);

it('creates the order and takes one use', function (?int $maxUses) {
    $coupon = billingCoupon(['max_uses' => $maxUses]);

    $order = app(CouponService::class)->reserve($coupon, fn (): Order => billingOrder(['coupon_id' => $coupon->id]));

    expect($order->exists)->toBeTrue()
        ->and($coupon->refresh()->used_count)->toBe(1);
})->with(['limited' => 1, 'unlimited' => null]);

it('does not keep the order when the last use is gone', function () {
    $coupon = billingCoupon(['max_uses' => 1]);
    $reserve = fn (): Order => app(CouponService::class)
        ->reserve($coupon, fn (): Order => billingOrder(['coupon_id' => $coupon->id]));
    $reserve();

    expect($reserve)->toThrow(ValidationException::class, COUPON_USED_UP)
        ->and(Order::query()->count())->toBe(1)
        ->and($coupon->refresh()->used_count)->toBe(1);
});

it('refuses a second order with the same coupon with a validation error', function () {
    $coupon = billingCoupon();
    $first = billingOrder(['coupon_id' => $coupon->id], OrderStatusEnum::SUCCESS);

    $reserve = fn (): Order => app(CouponService::class)->reserve(
        $coupon,
        fn (): Order => billingOrder(['user_id' => $first->user_id, 'coupon_id' => $coupon->id]),
    );

    expect($reserve)->toThrow(ValidationException::class, COUPON_ALREADY_USED)
        ->and($coupon->refresh()->used_count)->toBe(0);
});

it('does not blame the coupon for a second pending order', function () {
    $coupon = billingCoupon();
    $first = billingOrder();

    app(CouponService::class)->reserve(
        $coupon,
        fn (): Order => billingOrder(['user_id' => $first->user_id, 'coupon_id' => $coupon->id]),
    );
})->throws(UniqueConstraintViolationException::class, 'orders_one_pending_per_user');

it('refuses a coupon that was deleted before the order was created', function () {
    $coupon = billingCoupon();
    $coupon->delete();

    app(CouponService::class)->reserve($coupon, fn (): Order => billingOrder(['coupon_id' => $coupon->id]));
})->throws(ValidationException::class, COUPON_NOT_ACTIVE);
