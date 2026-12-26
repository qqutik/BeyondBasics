<?php

declare(strict_types=1);

namespace App\Modules\Enrollment\DTO\Lesson;

use App\Modules\Enrollment\DTO\BaseDTO;

/**
 * What the player reports while a lesson is being watched.
 */
final class WatchedLessonDTO extends BaseDTO
{
    public function __construct(
        public readonly int $userId,
        public readonly string $courseUuid,
        public readonly int $lessonId,
        public readonly int $watchedSec,
    ) {}
}
