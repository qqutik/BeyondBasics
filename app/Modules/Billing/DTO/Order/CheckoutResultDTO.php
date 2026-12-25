<?php

declare(strict_types=1);

namespace App\Modules\Billing\DTO\Order;

use App\Modules\Billing\DTO\BaseDTO;
use App\Modules\Billing\Enums\OrderStatusEnum;

final class CheckoutResultDTO extends BaseDTO
{
    /**
     * @param  string|null  $checkoutUrl  payment page; null when a coupon covered everything and the order is already paid
     */
    public function __construct(
        public readonly string $orderUuid,
        public readonly OrderStatusEnum $status,
        public readonly ?string $checkoutUrl,
    ) {}
}
