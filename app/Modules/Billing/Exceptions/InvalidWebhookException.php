<?php

declare(strict_types=1);

namespace App\Modules\Billing\Exceptions;

use RuntimeException;

/**
 * The webhook was not sent by the provider, is too old or cannot be read.
 */
final class InvalidWebhookException extends RuntimeException {}
