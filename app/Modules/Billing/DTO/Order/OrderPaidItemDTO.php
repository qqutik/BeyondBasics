<?php

declare(strict_types=1);

namespace App\Modules\Billing\DTO\Order;

use App\Modules\Billing\DTO\BaseDTO;
use App\Shared\ValueObjects\Money;

final class OrderPaidItemDTO extends BaseDTO
{
    /**
     * @param  int  $orderItemId  a refund of a single course refers to it
     * @param  Money  $price  before the discount
     */
    public function __construct(
        public readonly int $orderItemId,
        public readonly int $courseId,
        public readonly int $courseVersionId,
        public readonly int $authorId,
        public readonly Money $price,
        public readonly Money $discount,
        public readonly Money $authorShare,
        public readonly Money $platformFee,
    ) {}
}
