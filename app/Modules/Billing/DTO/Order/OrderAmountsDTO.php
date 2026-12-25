<?php

declare(strict_types=1);

namespace App\Modules\Billing\DTO\Order;

use App\Modules\Billing\DTO\BaseDTO;
use App\Shared\ValueObjects\Money;

/**
 * Amounts of an order. Subtotal and discount are the exact sums of the items; total = subtotal - discount.
 */
final class OrderAmountsDTO extends BaseDTO
{
    /**
     * @param  list<OrderItemAmountsDTO>  $items  in the order the courses were given
     */
    public function __construct(
        public readonly Money $subtotal,
        public readonly Money $discount,
        public readonly Money $total,
        public readonly array $items,
    ) {}
}
