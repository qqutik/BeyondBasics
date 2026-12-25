<?php

declare(strict_types=1);

namespace App\Modules\Billing\Exceptions;

use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * The webhook was not sent by the provider, is too old or cannot be read (400).
 */
final class InvalidWebhookException extends BadRequestHttpException {}
