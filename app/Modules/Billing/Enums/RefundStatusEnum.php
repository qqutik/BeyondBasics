<?php

declare(strict_types=1);

namespace App\Modules\Billing\Enums;

enum RefundStatusEnum: string
{
    case PENDING = 'pending';
    case SUCCEEDED = 'succeeded';
    case FAILED = 'failed';
}
