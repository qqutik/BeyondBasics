<?php

declare(strict_types=1);

namespace App\Modules\Enrollment\Events;

/**
 * The student has completed every lesson of their version of the course. Fired once per enrollment.
 *
 * Must not be lost: a certificate depends on it. So it is dispatched inside the transaction, and its listeners
 * are queued on the "transactional" connection (RULES.md, section 5).
 */
final readonly class CourseCompletedEvent
{
    public function __construct(
        public int $enrollmentId,
        public int $userId,
        public int $courseId,
    ) {}
}
