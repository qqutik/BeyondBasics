<?php

declare(strict_types=1);

namespace App\Modules\Billing\Jobs;

use App\Modules\Billing\Services\RefundService;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Sends a stored refund to the payment provider. Safe to run twice: the provider knows the refund by its uuid.
 */
final class ProcessRefundJob implements ShouldQueueAfterCommit
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> seconds */
    public array $backoff = [10, 60, 300, 900];

    // Must stay below retry_after of the queue connection, otherwise a second worker takes a job that still runs.
    public int $timeout = 30;

    public function __construct(public readonly int $refundId) {}

    public function handle(RefundService $refundService): void
    {
        $refundService->submit($this->refundId);
    }
}
