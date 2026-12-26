<?php

declare(strict_types=1);

namespace App\Modules\Enrollment\Listeners;

use App\Modules\Billing\Events\OrderPaidEvent;
use App\Modules\Enrollment\Services\EnrollmentService;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Opens the courses of a paid order. Safe to run twice: an order item opens its course only once.
 */
final class GrantAccessListener implements ShouldQueue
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

    public function handle(OrderPaidEvent $event): void
    {
        $orderPaidDTO = $event->orderPaidDTO;

        foreach ($orderPaidDTO->items as $itemDTO) {
            $this->enrollmentService->grant($orderPaidDTO->userId, $itemDTO, $orderPaidDTO->paidAt);
        }
    }
}
