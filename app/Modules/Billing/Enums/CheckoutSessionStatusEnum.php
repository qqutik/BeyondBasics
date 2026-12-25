<?php

declare(strict_types=1);

namespace App\Modules\Billing\Enums;

/**
 * State of a checkout session on the provider's side, not of our order.
 */
enum CheckoutSessionStatusEnum: string
{
    case OPEN = 'open';
    case COMPLETE = 'complete';
    case EXPIRED = 'expired';
}
