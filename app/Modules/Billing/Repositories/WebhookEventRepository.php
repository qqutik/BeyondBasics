<?php

declare(strict_types=1);

namespace App\Modules\Billing\Repositories;

use App\Modules\Billing\Enums\PaymentProviderEnum;
use App\Modules\Billing\Models\WebhookEvent;
use App\Modules\Billing\Sdk\DTO\WebhookEventDTO;

final readonly class WebhookEventRepository
{
    /**
     * Stores the event unless it is already there, and returns the stored row.
     * The UNIQUE constraint decides, so parallel deliveries of one event cannot make two rows.
     */
    public function storeOnce(PaymentProviderEnum $providerEnum, WebhookEventDTO $eventDTO): WebhookEvent
    {
        $key = ['provider' => $providerEnum->value, 'event_id' => $eventDTO->id];
        $now = now();

        // A bulk insert skips the model's casts and timestamps.
        WebhookEvent::query()->insertOrIgnore([
            ...$key,
            'type' => $eventDTO->type,
            'payload' => json_encode($eventDTO->payload, JSON_THROW_ON_ERROR),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return WebhookEvent::query()->where($key)->firstOrFail();
    }

    /**
     * The event with its row locked until the end of the transaction. Call it inside one.
     */
    public function findOneByIdForUpdate(int $webhookEventId): WebhookEvent
    {
        return WebhookEvent::query()->lockForUpdate()->findOrFail($webhookEventId);
    }

    public function markAsProcessed(WebhookEvent $webhookEvent): void
    {
        $webhookEvent->processed_at = now();
        $webhookEvent->save();
    }
}
