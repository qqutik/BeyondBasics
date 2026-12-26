<?php

declare(strict_types=1);

namespace App\Modules\Billing\Events;

use App\Modules\Billing\DTO\Order\OrderRefundedDTO;

/**
 * The provider has confirmed a refund of a paid order. Fired once per refund.
 * Not fired when a payment for a closed order is given back: that order never gave access or income.
 *
 * Must not be lost, so it is dispatched inside the transaction that changes the order, not after it.
 * Every listener is queued on the "transactional" connection.
 */
final readonly class OrderRefundedEvent
{
    public function __construct(public OrderRefundedDTO $orderRefundedDTO) {}
}
