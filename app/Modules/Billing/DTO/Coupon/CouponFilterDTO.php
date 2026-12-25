<?php

declare(strict_types=1);

namespace App\Modules\Billing\DTO\Coupon;

use App\Modules\Billing\DTO\BaseDTO;

final class CouponFilterDTO extends BaseDTO
{
    /**
     * @param  string|null  $code  a part of the code, upper case
     */
    public function __construct(
        public readonly ?string $code,
        public readonly int $perPage,
    ) {}
}
