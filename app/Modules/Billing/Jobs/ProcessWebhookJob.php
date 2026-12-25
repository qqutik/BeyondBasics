<?php

declare(strict_types=1);

namespace App\Modules\Billing\Jobs;

use App\Modules\Billing\Services\WebhookService;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Applies a stored webhook event. Safe to run twice: WebhookService locks the event and skips a processed one.
 */
final class ProcessWebhookJob implements ShouldQueueAfterCommit
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> seconds */
    public array $backoff = [10, 60, 300, 900];

    // Must stay below retry_after of the queue connection, otherwise a second worker takes a job that still runs.
    public int $timeout = 30;

    public function __construct(public readonly int $webhookEventId) {}

    public function handle(WebhookService $webhookService): void
    {
        $webhookService->process($this->webhookEventId);
    }
}
