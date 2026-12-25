<?php

declare(strict_types=1);

namespace App\Modules\Billing\Events;

use App\Modules\Billing\DTO\Order\OrderRefundedDTO;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * The provider has confirmed a refund of a paid order. Fired once per refund.
 * Not fired when a payment for a closed order is given back: that order never gave access or income.
 */
final readonly class OrderRefundedEvent implements ShouldDispatchAfterCommit
{
    public function __construct(public OrderRefundedDTO $orderRefundedDTO) {}
}
