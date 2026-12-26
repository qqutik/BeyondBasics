<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Resources\Catalog;

use App\Modules\Catalog\DTO\Course\CourseStructureDTO;
use App\Modules\Catalog\DTO\Course\CourseStructureLessonDTO;
use App\Modules\Catalog\DTO\Course\CourseStructureSectionDTO;
use App\Modules\Catalog\Models\Course;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Public course page: the card + description + curriculum. The card and the description are current, the sections
 * and lessons come from the published version: exactly what a student gets, and only what passed the moderation.
 * Lessons show only what a visitor may see before buying: no body, no media.
 */
final class CatalogCourseDetailResource extends JsonResource
{
    private ?CourseStructureDTO $structureDTO = null;

    public function withStructure(?CourseStructureDTO $structureDTO): self
    {
        $this->structureDTO = $structureDTO;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Course $course */
        $course = $this->resource;

        return [
            ...(new CatalogCourseResource($course))->toArray($request),
            'description' => $course->description,
            'sections' => array_map(static fn (CourseStructureSectionDTO $sectionDTO): array => [
                'title' => $sectionDTO->title,
                'position' => $sectionDTO->position,
                'lessons' => array_map(static fn (CourseStructureLessonDTO $lessonDTO): array => [
                    'id' => $lessonDTO->id,
                    'title' => $lessonDTO->title,
                    'type' => $lessonDTO->type->value,
                    'duration_sec' => $lessonDTO->durationSec,
                    'is_preview' => $lessonDTO->isPreview,
                ], $sectionDTO->lessons),
            ], $this->structureDTO->sections ?? []),
        ];
    }
}
