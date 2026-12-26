<?php

declare(strict_types=1);

namespace App\Modules\Enrollment\Http\Resources;

use App\Modules\Catalog\DTO\Course\CourseDirectoryDTO;
use App\Modules\Catalog\DTO\Course\CourseStructureDTO;
use App\Modules\Catalog\DTO\Course\CourseStructureLessonDTO;
use App\Modules\Catalog\DTO\Course\CourseStructureSectionDTO;
use App\Modules\Enrollment\Models\Enrollment;
use App\Modules\Enrollment\Models\LessonProgress;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A course the student has access to. The title is current, the sections and lessons are of the student's version.
 */
final class StudentCourseResource extends JsonResource
{
    private ?CourseDirectoryDTO $courseDTO = null;

    private int $progressPercent = 0;

    private ?CourseStructureDTO $structureDTO = null;

    /** @var array<int, LessonProgress> */
    private array $lessonProgress = [];

    public function withCourse(?CourseDirectoryDTO $courseDTO): self
    {
        $this->courseDTO = $courseDTO;

        return $this;
    }

    public function withProgressPercent(int $progressPercent): self
    {
        $this->progressPercent = $progressPercent;

        return $this;
    }

    /**
     * Only for the course page: the list has no sections.
     *
     * @param  array<int, LessonProgress>  $lessonProgress  keyed by lesson id
     */
    public function withStructure(CourseStructureDTO $structureDTO, array $lessonProgress): self
    {
        $this->structureDTO = $structureDTO;
        $this->lessonProgress = $lessonProgress;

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
            'progress_percent' => $this->progressPercent,
            // Not the same as 100%: a purchase may bring a version with other lessons, and the completion is never reset.
            'completed_at' => $enrollment->completed_at?->toIso8601String(),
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
        $progress = $this->lessonProgress[$lessonDTO->id] ?? null;

        return [
            'id' => $lessonDTO->id,
            'title' => $lessonDTO->title,
            'type' => $lessonDTO->type,
            'duration_sec' => $lessonDTO->durationSec,
            'is_preview' => $lessonDTO->isPreview,
            'is_unlocked' => $enrollment->isLessonUnlocked($lessonDTO),
            'unlocks_at' => $enrollment->lessonUnlocksAt($lessonDTO)?->toIso8601String(),
            'watched_sec' => $progress->watched_sec ?? 0,
            'completed_at' => $progress?->completed_at?->toIso8601String(),
        ];
    }
}
