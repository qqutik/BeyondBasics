<?php

declare(strict_types=1);

namespace App\Modules\Billing\Sdk\DTO;

use App\Modules\Billing\DTO\BaseDTO;
use App\Modules\Billing\Enums\RefundStatusEnum;

final class RefundResponseDTO extends BaseDTO
{
    public function __construct(
        public readonly string $id,
        public readonly RefundStatusEnum $status,
        public readonly ?int $httpStatus,
    ) {}
}
