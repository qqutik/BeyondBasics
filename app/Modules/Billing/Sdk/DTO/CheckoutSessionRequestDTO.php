<?php

declare(strict_types=1);

namespace App\Modules\Billing\Sdk\DTO;

use App\Modules\Billing\DTO\BaseDTO;
use DateTimeImmutable;

final class CheckoutSessionRequestDTO extends BaseDTO
{
    /**
     * @param  string  $orderUuid  also the idempotency key: one order never gets two sessions
     * @param  non-empty-list<CheckoutLineItemDTO>  $lineItems
     */
    public function __construct(
        public readonly string $orderUuid,
        public readonly array $lineItems,
        public readonly string $successUrl,
        public readonly string $cancelUrl,
        public readonly DateTimeImmutable $expiresAt,
    ) {}
}
