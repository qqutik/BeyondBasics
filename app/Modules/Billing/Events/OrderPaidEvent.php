<?php

declare(strict_types=1);

namespace App\Modules\Billing\Events;

use App\Modules\Billing\DTO\Order\OrderPaidDTO;

/**
 * The order has been paid, or cost nothing after the coupon. Fired once per order.
 *
 * Must not be lost, so it is dispatched inside the transaction that changes the order, not after it.
 * Every listener is queued on the "transactional" connection.
 */
final readonly class OrderPaidEvent
{
    public function __construct(public OrderPaidDTO $orderPaidDTO) {}
}
