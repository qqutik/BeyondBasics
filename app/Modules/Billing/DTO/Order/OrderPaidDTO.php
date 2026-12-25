<?php

declare(strict_types=1);

namespace App\Modules\Billing\DTO\Order;

use App\Modules\Billing\DTO\BaseDTO;

/**
 * Everything Enrollment and Payouts need about a paid order, so they do not have to ask Billing back.
 */
final class OrderPaidDTO extends BaseDTO
{
    /**
     * @param  list<OrderPaidItemDTO>  $items
     */
    public function __construct(
        public readonly int $orderId,
        public readonly int $userId,
        public readonly array $items,
    ) {}
}
