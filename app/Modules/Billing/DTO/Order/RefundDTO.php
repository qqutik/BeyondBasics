<?php

declare(strict_types=1);

namespace App\Modules\Billing\DTO\Order;

use App\Modules\Billing\DTO\BaseDTO;

/**
 * What the buyer asked to give back. Whether it can be refunded is decided by RefundService.
 */
final class RefundDTO extends BaseDTO
{
    /**
     * @param  int|null  $courseId  one course of the order; null for everything that is left
     */
    public function __construct(
        public readonly int $userId,
        public readonly string $orderUuid,
        public readonly ?int $courseId,
    ) {}
}
