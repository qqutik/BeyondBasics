<?php

declare(strict_types=1);

namespace App\Modules\Billing\Sdk\DTO;

use App\Modules\Billing\DTO\BaseDTO;

/**
 * An event whose signature has been checked.
 */
final class WebhookEventDTO extends BaseDTO
{
    /**
     * @param  array<array-key, mixed>  $payload  the whole event as the provider sent it
     */
    public function __construct(
        public readonly string $id,
        public readonly string $type,
        public readonly array $payload,
    ) {}
}
