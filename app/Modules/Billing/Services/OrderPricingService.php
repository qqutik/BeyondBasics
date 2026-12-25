<?php

declare(strict_types=1);

namespace App\Modules\Billing\Services;

use App\Modules\Billing\DTO\Order\OrderAmountsDTO;
use App\Modules\Billing\DTO\Order\OrderItemAmountsDTO;
use App\Modules\Billing\Models\Coupon;
use App\Modules\Catalog\DTO\Course\CourseDirectoryDTO;
use App\Shared\Exceptions\CurrencyMismatchException;
use App\Shared\ValueObjects\Money;
use InvalidArgumentException;

/**
 * Pure calculation: no database, no HTTP. Whether the courses can be bought and the coupon can be used
 * is decided by the caller.
 */
final readonly class OrderPricingService
{
    /**
     * A coupon that matches none of the courses gives a zero discount.
     *
     * @param  array<int, CourseDirectoryDTO>  $courseDTOs  at least one, each course once
     * @param  int  $platformFeeBps  platform fee in basis points, 0..10000
     *
     * @throws CurrencyMismatchException courses in different currencies, or a FIXED coupon in another one
     */
    public function calculate(array $courseDTOs, ?Coupon $coupon, int $platformFeeBps): OrderAmountsDTO
    {
        $courseDTOs = array_values($courseDTOs);

        if ($courseDTOs === []) {
            throw new InvalidArgumentException('Cannot price an order without courses.');
        }

        if ($platformFeeBps < 0 || $platformFeeBps > Money::FULL_BASIS_POINTS) {
            throw new InvalidArgumentException('Platform fee must be between 0 and 100%.');
        }

        $zero = Money::zero($courseDTOs[0]->currency);
        $prices = array_map(
            static fn (CourseDirectoryDTO $courseDTO): Money => Money::of($courseDTO->price, $courseDTO->currency),
            $courseDTOs,
        );
        $subtotal = array_reduce($prices, static fn (Money $sum, Money $price): Money => $sum->add($price), $zero);
        $discounts = $coupon === null ? [] : $this->splitDiscount($courseDTOs, $coupon, $zero);

        $discount = $zero;
        $items = [];

        foreach ($courseDTOs as $index => $courseDTO) {
            $itemDiscount = $discounts[$index] ?? $zero;
            $paid = $prices[$index]->subtract($itemDiscount);
            // The author gets the remainder, so rounding of the fee never loses or adds a cent.
            $platformFee = $paid->percentage($platformFeeBps);

            $discount = $discount->add($itemDiscount);
            $items[] = new OrderItemAmountsDTO(
                courseId: $courseDTO->id,
                price: $prices[$index],
                discount: $itemDiscount,
                authorShare: $paid->subtract($platformFee),
                platformFee: $platformFee,
            );
        }

        return new OrderAmountsDTO(
            subtotal: $subtotal,
            discount: $discount,
            total: $subtotal->subtract($discount),
            items: $items,
        );
    }

    /**
     * The discount is taken once from the sum of the matching courses, then split in proportion to their prices:
     * a FIXED coupon must not be applied to every course again.
     *
     * @param  list<CourseDirectoryDTO>  $courseDTOs
     * @return array<int, Money> by index in $courseDTOs, only the courses the coupon covers
     */
    private function splitDiscount(array $courseDTOs, Coupon $coupon, Money $zero): array
    {
        $ratios = [];

        foreach ($courseDTOs as $index => $courseDTO) {
            if ($coupon->appliesTo($courseDTO->id, $courseDTO->authorId)) {
                $ratios[$index] = $courseDTO->price;
            }
        }

        $base = Money::of(array_sum($ratios), $zero->currency());

        // Nothing matches or everything is free: allocate() does not accept ratios that add up to zero.
        return $base->isZero() ? [] : $coupon->discountFor($base)->allocate($ratios);
    }
}
