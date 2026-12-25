<?php

declare(strict_types=1);

namespace App\Modules\Billing\Models;

use App\Modules\Billing\Enums\PaymentProviderEnum;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One incoming event of a payment provider, stored once however many times it is delivered.
 *
 * @property int $id
 * @property PaymentProviderEnum $provider
 * @property string $event_id Id of the event in the provider's system
 * @property string $type The provider's own name of the event
 * @property array<array-key, mixed> $payload The whole event as the provider sent it, may hold the buyer's personal data. Empty after the retention period
 * @property Carbon|null $processed_at null until the event has been applied
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
final class WebhookEvent extends Model
{
    public function isProcessed(): bool
    {
        return $this->processed_at !== null;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'provider' => PaymentProviderEnum::class,
            'payload' => 'array',
            'processed_at' => 'datetime',
        ];
    }
}
