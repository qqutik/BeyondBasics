<?php

declare(strict_types=1);

namespace App\Modules\Billing\Events;

use App\Modules\Billing\DTO\Order\OrderPaidDTO;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * The order has been paid, or cost nothing after the coupon. Fired once per order.
 */
final readonly class OrderPaidEvent implements ShouldDispatchAfterCommit
{
    public function __construct(public OrderPaidDTO $orderPaidDTO) {}
}
