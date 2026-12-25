<?php

declare(strict_types=1);

namespace App\Modules\Billing\Exceptions;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Another checkout or a payment of the same buyer got in the way. The message is shown to the buyer (409).
 */
final class CheckoutConflictException extends ConflictHttpException
{
    public static function alreadyPaid(): self
    {
        return new self('Your previous order has just been paid. Check your orders before buying again.');
    }

    public static function parallelCheckout(): self
    {
        return new self('Another checkout is in progress. Please try again.');
    }
}
