<?php

declare(strict_types=1);

namespace App\Modules\Billing\DTO\Order;

use App\Modules\Billing\DTO\BaseDTO;

/**
 * Everything Enrollment and Payouts need about a refund, so they do not have to ask Billing back.
 */
final class OrderRefundedDTO extends BaseDTO
{
    /**
     * @param  int  $refundId  one order may have several refunds
     * @param  list<OrderPaidItemDTO>  $items  only the items given back by this refund, each of them completely
     */
    public function __construct(
        public readonly int $refundId,
        public readonly int $orderId,
        public readonly int $userId,
        public readonly array $items,
    ) {}
}
