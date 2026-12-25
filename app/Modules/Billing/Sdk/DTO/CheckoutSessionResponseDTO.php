<?php

declare(strict_types=1);

namespace App\Modules\Billing\Sdk\DTO;

use App\Modules\Billing\DTO\BaseDTO;
use App\Modules\Billing\Enums\CheckoutSessionStatusEnum;

final class CheckoutSessionResponseDTO extends BaseDTO
{
    /**
     * @param  string|null  $url  payment page, only while the session is open
     */
    public function __construct(
        public readonly string $id,
        public readonly CheckoutSessionStatusEnum $status,
        public readonly ?string $url,
        public readonly ?int $httpStatus,
    ) {}
}
