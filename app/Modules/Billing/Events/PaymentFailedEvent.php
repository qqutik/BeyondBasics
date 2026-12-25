<?php

declare(strict_types=1);

namespace App\Modules\Billing\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * The time to pay for the order has run out. Fired once per order.
 * Not fired for a declined card (the buyer can try another one) or an order replaced by a newer checkout.
 */
final readonly class PaymentFailedEvent implements ShouldDispatchAfterCommit
{
    public function __construct(
        public int $orderId,
        public int $userId,
    ) {}
}
