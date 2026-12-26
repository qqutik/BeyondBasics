<?php

declare(strict_types=1);

namespace App\Modules\Enrollment\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * The student has got access to the course. Fired once per enrollment.
 * Not fired when a free enrollment becomes a purchase: the student already had access.
 */
final readonly class EnrollmentCreatedEvent implements ShouldDispatchAfterCommit
{
    public function __construct(
        public int $enrollmentId,
        public int $userId,
        public int $courseId,
    ) {}
}
