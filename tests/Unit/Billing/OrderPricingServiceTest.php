<?php

declare(strict_types=1);

use App\Modules\Billing\DTO\Order\OrderAmountsDTO;
use App\Modules\Billing\DTO\Order\OrderItemAmountsDTO;
use App\Modules\Billing\Enums\CouponTypeEnum;
use App\Modules\Billing\Models\Coupon;
use App\Modules\Billing\Services\OrderPricingService;
use App\Modules\Catalog\DTO\Course\CourseDirectoryDTO;
use App\Modules\Catalog\Enums\Course\CourseStatusEnum;
use App\Shared\Enums\CurrencyEnum;
use App\Shared\Exceptions\CurrencyMismatchException;

function pricedCourse(int $id, int $price, int $authorId = 1, CurrencyEnum $currency = CurrencyEnum::USD): CourseDirectoryDTO
{
    return new CourseDirectoryDTO(
        id: $id,
        uuid: "uuid-{$id}",
        authorId: $authorId,
        categoryId: null,
        slug: "course-{$id}",
        title: "Course {$id}",
        status: CourseStatusEnum::PUBLISHED,
        price: $price,
        currency: $currency,
        publishedVersionId: $id,
        publishedAt: null,
    );
}

function percentCoupon(int $percent, ?int $courseId = null, ?int $authorId = null): Coupon
{
    return new Coupon([
        'type' => CouponTypeEnum::PERCENT, 'value' => $percent, 'course_id' => $courseId, 'user_id' => $authorId,
    ]);
}

function fixedCoupon(int $value, CurrencyEnum $currency = CurrencyEnum::USD): Coupon
{
    return new Coupon(['type' => CouponTypeEnum::FIXED, 'value' => $value, 'currency' => $currency]);
}

/**
 * @return list<int> subtotal, discount, total
 */
function orderAmounts(OrderAmountsDTO $amountsDTO): array
{
    return [$amountsDTO->subtotal->amount(), $amountsDTO->discount->amount(), $amountsDTO->total->amount()];
}

/**
 * @return list<list<int>> course id, price, discount, author share, platform fee
 */
function itemAmounts(OrderAmountsDTO $amountsDTO): array
{
    return array_map(static fn (OrderItemAmountsDTO $itemDTO): array => [
        $itemDTO->courseId,
        $itemDTO->price->amount(),
        $itemDTO->discount->amount(),
        $itemDTO->authorShare->amount(),
        $itemDTO->platformFee->amount(),
    ], $amountsDTO->items);
}

it('splits the full price between the author and the platform without a coupon', function () {
    $amountsDTO = (new OrderPricingService)->calculate([pricedCourse(1, 1999), pricedCourse(2, 2999)], null, 2000);

    expect(orderAmounts($amountsDTO))->toBe([4998, 0, 4998])
        ->and(itemAmounts($amountsDTO))->toBe([[1, 1999, 0, 1599, 400], [2, 2999, 0, 2399, 600]]);
});

it('takes the platform fee from the price after the discount', function () {
    $amountsDTO = (new OrderPricingService)->calculate([pricedCourse(1, 10000)], percentCoupon(20), 2000);

    expect(orderAmounts($amountsDTO))->toBe([10000, 2000, 8000])
        ->and(itemAmounts($amountsDTO))->toBe([[1, 10000, 2000, 6400, 1600]]);
});

it('takes a fixed discount once and splits it in proportion to the prices', function () {
    $amountsDTO = (new OrderPricingService)->calculate(
        [pricedCourse(1, 1999), pricedCourse(2, 2999), pricedCourse(3, 999)],
        fixedCoupon(500),
        2000,
    );

    expect(orderAmounts($amountsDTO))->toBe([5997, 500, 5497])
        ->and(itemAmounts($amountsDTO))->toBe([
            [1, 1999, 167, 1466, 366],
            [2, 2999, 250, 2199, 550],
            [3, 999, 83, 733, 183],
        ]);
});

it('charges nothing when the coupon covers the whole price', function (Coupon $coupon) {
    $amountsDTO = (new OrderPricingService)->calculate([pricedCourse(1, 1999), pricedCourse(2, 1)], $coupon, 2000);

    expect(orderAmounts($amountsDTO))->toBe([2000, 2000, 0])
        ->and(itemAmounts($amountsDTO))->toBe([[1, 1999, 1999, 0, 0], [2, 1, 1, 0, 0]]);
})->with([
    '100 percent' => fn () => percentCoupon(100),
    'fixed above the price' => fn () => fixedCoupon(999999),
]);

it('discounts only the courses the coupon covers', function (Coupon $coupon, array $discounts) {
    $amountsDTO = (new OrderPricingService)->calculate(
        [pricedCourse(1, 1000, authorId: 7), pricedCourse(2, 2000, authorId: 8), pricedCourse(3, 3000, authorId: 8)],
        $coupon,
        2000,
    );

    expect(array_column(itemAmounts($amountsDTO), 2))->toBe($discounts)
        ->and($amountsDTO->discount->amount())->toBe(array_sum($discounts));
})->with([
    'one course' => [fn () => percentCoupon(10, courseId: 2), [0, 200, 0]],
    'one author' => [fn () => percentCoupon(10, authorId: 8), [0, 200, 300]],
    'course and its author' => [fn () => percentCoupon(10, courseId: 2, authorId: 8), [0, 200, 0]],
    'course of another author' => [fn () => percentCoupon(10, courseId: 2, authorId: 7), [0, 0, 0]],
    'course not in the order' => [fn () => percentCoupon(10, courseId: 99), [0, 0, 0]],
]);

it('gives no discount on a free course', function () {
    $amountsDTO = (new OrderPricingService)->calculate([pricedCourse(1, 0)], percentCoupon(50), 2000);

    expect(orderAmounts($amountsDTO))->toBe([0, 0, 0])
        ->and(itemAmounts($amountsDTO))->toBe([[1, 0, 0, 0, 0]]);
});

it('keeps items and order equal to the cent on awkward prices', function () {
    $prices = [1, 3, 7, 333, 1999, 2999, 99999];
    $courseDTOs = array_map(pricedCourse(...), array_keys($prices), $prices);
    $coupons = [...array_map(percentCoupon(...), range(1, 100)), ...array_map(fixedCoupon(...), range(1, 106000, 997))];

    foreach ($coupons as $coupon) {
        $amountsDTO = (new OrderPricingService)->calculate($courseDTOs, $coupon, 1733);
        $rows = itemAmounts($amountsDTO);

        expect(array_sum(array_column($rows, 3)) + array_sum(array_column($rows, 4)))->toBe($amountsDTO->total->amount())
            ->and(array_sum(array_column($rows, 2)))->toBe($amountsDTO->discount->amount());

        foreach ($rows as [, $price, $discount, $authorShare, $platformFee]) {
            expect($price - $discount)->toBe($authorShare + $platformFee)
                ->and(min($discount, $authorShare, $platformFee))->toBeGreaterThanOrEqual(0);
        }
    }
});

it('refuses courses in different currencies', function () {
    (new OrderPricingService)->calculate(
        [pricedCourse(1, 1000), pricedCourse(2, 1000, currency: CurrencyEnum::EUR)],
        null,
        2000,
    );
})->throws(CurrencyMismatchException::class);

it('refuses a fixed coupon in another currency', function () {
    (new OrderPricingService)->calculate([pricedCourse(1, 1000)], fixedCoupon(100, CurrencyEnum::EUR), 2000);
})->throws(CurrencyMismatchException::class);

it('refuses an order without courses', function () {
    (new OrderPricingService)->calculate([], null, 2000);
})->throws(InvalidArgumentException::class, 'without courses');

it('refuses a platform fee outside 0 to 100 percent', function (int $platformFeeBps) {
    (new OrderPricingService)->calculate([pricedCourse(1, 1000)], null, $platformFeeBps);
})->with([-1, 10001])->throws(InvalidArgumentException::class, 'Platform fee');
