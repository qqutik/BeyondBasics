<?php

declare(strict_types=1);

namespace App\Modules\Enrollment\Http\Resources;

use App\Modules\Catalog\DTO\Course\CourseDirectoryDTO;
use App\Modules\Catalog\DTO\Course\CourseStructureDTO;
use App\Modules\Catalog\DTO\Course\CourseStructureLessonDTO;
use App\Modules\Catalog\DTO\Course\CourseStructureSectionDTO;
use App\Modules\Enrollment\Models\Enrollment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A course the student has access to. The title is current, the sections and lessons are of the student's version.
 */
final class StudentCourseResource extends JsonResource
{
    private ?CourseDirectoryDTO $courseDTO = null;

    private ?CourseStructureDTO $structureDTO = null;

    public function withCourse(?CourseDirectoryDTO $courseDTO): self
    {
        $this->courseDTO = $courseDTO;

        return $this;
    }

    /**
     * Only for the course page: the list has no sections.
     */
    public function withStructure(CourseStructureDTO $structureDTO): self
    {
        $this->structureDTO = $structureDTO;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Enrollment $enrollment */
        $enrollment = $this->resource;

        return [
            'course' => $this->courseDTO === null ? null : [
                'uuid' => $this->courseDTO->uuid,
                'slug' => $this->courseDTO->slug,
                'title' => $this->courseDTO->title,
            ],
            ...(new EnrollmentResource($enrollment))->toArray($request),
            'sections' => $this->when($this->structureDTO !== null, fn (): array => array_map(
                fn (CourseStructureSectionDTO $sectionDTO): array => [
                    'title' => $sectionDTO->title,
                    'position' => $sectionDTO->position,
                    'lessons' => array_map(
                        fn (CourseStructureLessonDTO $lessonDTO): array => $this->lessonToArray($enrollment, $lessonDTO),
                        $sectionDTO->lessons,
                    ),
                ],
                $this->structureDTO->sections ?? [],
            )),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function lessonToArray(Enrollment $enrollment, CourseStructureLessonDTO $lessonDTO): array
    {
        return [
            'id' => $lessonDTO->id,
            'title' => $lessonDTO->title,
            'type' => $lessonDTO->type,
            'duration_sec' => $lessonDTO->durationSec,
            'is_preview' => $lessonDTO->isPreview,
            'is_unlocked' => $enrollment->isLessonUnlocked($lessonDTO),
            'unlocks_at' => $enrollment->lessonUnlocksAt($lessonDTO)?->toIso8601String(),
        ];
    }
}
