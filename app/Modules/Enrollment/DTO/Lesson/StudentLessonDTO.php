<?php

declare(strict_types=1);

namespace App\Modules\Enrollment\DTO\Lesson;

use App\Modules\Catalog\DTO\Course\CourseStructureLessonDTO;
use App\Modules\Enrollment\DTO\BaseDTO;

/**
 * A lesson the student may open now, with its text.
 */
final class StudentLessonDTO extends BaseDTO
{
    public function __construct(
        public readonly CourseStructureLessonDTO $lesson,
        public readonly ?string $body,
    ) {}
}
