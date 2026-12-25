<?php

declare(strict_types=1);

namespace App\Modules\Billing\DTO\Coupon;

use App\Modules\Billing\DTO\BaseDTO;

/**
 * A cart and the coupon the buyer wants to try on it. Only shape-checked, like CheckoutDTO.
 */
final class CouponValidateDTO extends BaseDTO
{
    /**
     * @param  list<int>  $courseIds  distinct, at least one
     * @param  string  $couponCode  upper case, as stored in coupons.code
     */
    public function __construct(
        public readonly int $userId,
        public readonly array $courseIds,
        public readonly string $couponCode,
    ) {}
}
