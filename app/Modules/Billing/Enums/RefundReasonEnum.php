<?php

declare(strict_types=1);

namespace App\Modules\Billing\Enums;

/**
 *  - BUYER_REQUEST: the buyer asked for it
 *  - CLOSED_ORDER:  automatic, the payment came after the order had been canceled or had expired
 */
enum RefundReasonEnum: string
{
    case BUYER_REQUEST = 'buyer_request';
    case CLOSED_ORDER = 'closed_order';
}
