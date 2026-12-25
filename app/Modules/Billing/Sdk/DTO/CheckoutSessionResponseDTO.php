<?php

declare(strict_types=1);

namespace App\Modules\Billing\Sdk\DTO;

use App\Modules\Billing\DTO\BaseDTO;
use App\Modules\Billing\Enums\CheckoutSessionStatusEnum;
use App\Shared\ValueObjects\Money;

final class CheckoutSessionResponseDTO extends BaseDTO
{
    /**
     * @param  string|null  $url  payment page, only while the session is open
     * @param  bool  $isPaid  the money has been received: a complete session alone does not prove it
     * @param  Money|null  $total  null when the provider gave no amount or a currency we do not support
     * @param  string|null  $paymentId  null until the buyer pays
     * @param  string|null  $orderUuid  null when the session was not created for one of our orders
     */
    public function __construct(
        public readonly string $id,
        public readonly CheckoutSessionStatusEnum $status,
        public readonly ?string $url,
        public readonly ?int $httpStatus,
        public readonly bool $isPaid,
        public readonly ?Money $total,
        public readonly ?string $paymentId,
        public readonly ?string $orderUuid,
    ) {}
}
