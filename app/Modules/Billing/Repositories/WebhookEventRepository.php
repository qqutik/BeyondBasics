<?php

declare(strict_types=1);

namespace App\Modules\Billing\Repositories;

use App\Modules\Billing\Enums\PaymentProviderEnum;
use App\Modules\Billing\Models\WebhookEvent;
use App\Modules\Billing\Sdk\DTO\WebhookEventDTO;
use Carbon\CarbonInterface;
use Illuminate\Support\LazyCollection;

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

    /**
     * Events that are not processed and have not been queued since the given time, read in chunks.
     *
     * @return LazyCollection<int, WebhookEvent>
     */
    public function findStuck(CarbonInterface $queuedBefore): LazyCollection
    {
        return WebhookEvent::query()
            ->select(['id', 'updated_at'])
            ->whereNull('processed_at')
            ->where('updated_at', '<', $queuedBefore)
            ->lazyById(100);
    }

    /**
     * Until an event is processed, updated_at is the time it was queued last.
     */
    public function markAsQueued(WebhookEvent $webhookEvent): void
    {
        $webhookEvent->touch();
    }

    public function markAsProcessed(WebhookEvent $webhookEvent): void
    {
        $webhookEvent->processed_at = now();
        $webhookEvent->save();
    }

    /**
     * Empties the payload, the row stays: its event_id is what stops a repeated delivery.
     *
     * @param  int  $limit  a batch: one huge UPDATE would keep its locks for too long
     * @return int how many rows were changed, less than the limit when nothing is left
     */
    public function clearPayloads(CarbonInterface $processedBefore, int $limit): int
    {
        return WebhookEvent::query()
            ->where('processed_at', '<', $processedBefore)
            ->whereRaw("payload <> '[]'::jsonb")
            ->limit($limit)
            ->update(['payload' => '[]']);
    }
}
