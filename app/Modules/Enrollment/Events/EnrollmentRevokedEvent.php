<?php

declare(strict_types=1);

namespace App\Modules\Enrollment\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * An enrollment that gave access no longer does. Fired once per enrollment.
 * The student may already have a new one for the same course, when it was refunded and bought again.
 */
final readonly class EnrollmentRevokedEvent implements ShouldDispatchAfterCommit
{
    public function __construct(
        public int $enrollmentId,
        public int $userId,
        public int $courseId,
    ) {}
}
