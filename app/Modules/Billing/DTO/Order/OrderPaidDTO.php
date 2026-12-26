<?php

declare(strict_types=1);

namespace App\Modules\Billing\DTO\Order;

use App\Modules\Billing\DTO\BaseDTO;
use DateTimeImmutable;

/**
 * Everything Enrollment and Payouts need about a paid order, so they do not have to ask Billing back.
 */
final class OrderPaidDTO extends BaseDTO
{
    /**
     * @param  DateTimeImmutable  $paidAt  listeners run later, their own clock is not the time of the payment
     * @param  list<OrderPaidItemDTO>  $items
     */
    public function __construct(
        public readonly int $orderId,
        public readonly int $userId,
        public readonly DateTimeImmutable $paidAt,
        public readonly array $items,
    ) {}
}
