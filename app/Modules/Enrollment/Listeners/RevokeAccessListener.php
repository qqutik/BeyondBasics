<?php

declare(strict_types=1);

namespace App\Modules\Enrollment\Listeners;

use App\Modules\Billing\Events\OrderRefundedEvent;
use App\Modules\Enrollment\Services\EnrollmentService;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Closes the courses given back by a refund, other courses of the order stay open. Safe to run twice.
 */
final class RevokeAccessListener implements ShouldQueue
{
    // The job is saved together with the order: a crash right after the commit does not lose it.
    public string $connection = 'transactional';

    public bool $afterCommit = false;

    public int $tries = 5;

    /** @var list<int> seconds */
    public array $backoff = [10, 60, 300, 900];

    // Must stay below retry_after of the queue connection, otherwise a second worker takes a job that still runs.
    public int $timeout = 30;

    public function __construct(private readonly EnrollmentService $enrollmentService) {}

    public function handle(OrderRefundedEvent $event): void
    {
        foreach ($event->orderRefundedDTO->items as $itemDTO) {
            $this->enrollmentService->revoke($event->orderRefundedDTO->userId, $itemDTO);
        }
    }
}
