<?php

declare(strict_types=1);

namespace App\Modules\Enrollment\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * The student has completed a lesson. Fired once per lesson of an enrollment.
 */
final readonly class LessonCompletedEvent implements ShouldDispatchAfterCommit
{
    public function __construct(
        public int $enrollmentId,
        public int $userId,
        public int $courseId,
        public int $lessonId,
    ) {}
}
