<?php

declare(strict_types=1);

namespace App\Modules\Billing\Sdk\DTO;

use App\Modules\Billing\DTO\BaseDTO;
use App\Shared\ValueObjects\Money;

final class CheckoutLineItemDTO extends BaseDTO
{
    /**
     * @param  Money  $price  what the buyer pays for this item, after the discount
     */
    public function __construct(
        public readonly string $title,
        public readonly Money $price,
    ) {}
}
