<?php

declare(strict_types=1);

namespace App\Modules\Billing\DTO\Order;

use App\Modules\Billing\DTO\BaseDTO;
use App\Shared\ValueObjects\Money;

/**
 * Amounts of one order item. Always: price - discount = authorShare + platformFee.
 */
final class OrderItemAmountsDTO extends BaseDTO
{
    /**
     * @param  Money  $price  before the discount
     */
    public function __construct(
        public readonly int $courseId,
        public readonly Money $price,
        public readonly Money $discount,
        public readonly Money $authorShare,
        public readonly Money $platformFee,
    ) {}
}
