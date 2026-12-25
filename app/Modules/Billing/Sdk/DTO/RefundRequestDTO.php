<?php

declare(strict_types=1);

namespace App\Modules\Billing\Sdk\DTO;

use App\Modules\Billing\DTO\BaseDTO;
use App\Shared\ValueObjects\Money;

final class RefundRequestDTO extends BaseDTO
{
    /**
     * @param  string  $refundUuid  idempotency key: a repeated call does not return the money twice
     * @param  string  $paymentId  orders.payment_id
     */
    public function __construct(
        public readonly string $refundUuid,
        public readonly string $paymentId,
        public readonly Money $amount,
    ) {}
}
