<?php

declare(strict_types=1);

namespace App\Modules\Billing\DTO\Order;

use App\Modules\Billing\DTO\BaseDTO;
use App\Modules\Billing\Enums\PaymentProviderEnum;

/**
 * What the buyer asked to pay for. Only shape-checked by CheckoutRequest:
 * whether the courses exist, are published, are not owned yet and share one currency,
 * and whether the coupon applies, is decided by the checkout service.
 */
final class CheckoutDTO extends BaseDTO
{
    /**
     * @param  list<int>  $courseIds  distinct, at least one
     * @param  string|null  $couponCode  upper case, as stored in coupons.code
     */
    public function __construct(
        public readonly int $userId,
        public readonly array $courseIds,
        public readonly ?string $couponCode,
        public readonly PaymentProviderEnum $provider,
    ) {}
}
