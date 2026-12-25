<?php

declare(strict_types=1);

namespace App\Modules\Billing\Sdk\DTO;

use App\Modules\Billing\DTO\BaseDTO;
use App\Modules\Billing\Enums\RefundStatusEnum;

final class RefundResponseDTO extends BaseDTO
{
    /**
     * @param  string|null  $refundUuid  null when the refund was not created by us, for example in the provider's dashboard
     */
    public function __construct(
        public readonly string $id,
        public readonly RefundStatusEnum $status,
        public readonly ?int $httpStatus,
        public readonly ?string $refundUuid,
    ) {}
}
