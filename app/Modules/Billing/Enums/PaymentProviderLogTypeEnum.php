<?php

declare(strict_types=1);

namespace App\Modules\Billing\Enums;

/**
 * Which call to the payment provider a payment_provider_logs row describes, successful or not.
 */
enum PaymentProviderLogTypeEnum: string
{
    case CHECKOUT_CREATE = 'checkout_create';
    case CHECKOUT_GET = 'checkout_get';
    case CHECKOUT_EXPIRE = 'checkout_expire';
    case REFUND_CREATE = 'refund_create';
    case REFUND_GET = 'refund_get';
}
