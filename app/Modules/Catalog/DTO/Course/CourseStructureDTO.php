<?php

declare(strict_types=1);

namespace App\Modules\Catalog\DTO\Course;

use App\Modules\Catalog\DTO\BaseDTO;
use DateTimeImmutable;

/**
 * Structure of one published version of a course, read from course_versions.snapshot.
 */
final class CourseStructureDTO extends BaseDTO
{
    /**
     * @param  list<CourseStructureSectionDTO>  $sections
     */
    public function __construct(
        public readonly int $courseId,
        public readonly int $versionId,
        public readonly int $version,
        public readonly DateTimeImmutable $publishedAt,
        public readonly string $title,
        public readonly array $sections,
    ) {}

    /**
     * @param  array<array-key, mixed>  $data  course_versions.snapshot with the columns of its row, or toArray() of this DTO
     */
    public static function fromSnapshot(array $data): self
    {
        $sections = is_array($data['sections'] ?? null) ? $data['sections'] : [];

        return new self(
            courseId: is_numeric($data['course_id'] ?? null) ? (int) $data['course_id'] : 0,
            versionId: is_numeric($data['version_id'] ?? null) ? (int) $data['version_id'] : 0,
            version: is_numeric($data['version'] ?? null) ? (int) $data['version'] : 0,
            publishedAt: new DateTimeImmutable(is_string($data['published_at'] ?? null) ? $data['published_at'] : '@0'),
            title: is_string($data['title'] ?? null) ? $data['title'] : '',
            sections: array_values(array_map(
                static fn (array $section): CourseStructureSectionDTO => CourseStructureSectionDTO::fromSnapshot($section),
                array_filter($sections, is_array(...)),
            )),
        );
    }

    public function findLesson(int $lessonId): ?CourseStructureLessonDTO
    {
        foreach ($this->sections as $section) {
            foreach ($section->lessons as $lesson) {
                if ($lesson->id === $lessonId) {
                    return $lesson;
                }
            }
        }

        return null;
    }

    /**
     * @return list<int>
     */
    public function lessonIds(): array
    {
        $ids = [];

        foreach ($this->sections as $section) {
            foreach ($section->lessons as $lesson) {
                $ids[] = $lesson->id;
            }
        }

        return $ids;
    }

    public function totalDurationSec(): int
    {
        $total = 0;

        foreach ($this->sections as $section) {
            foreach ($section->lessons as $lesson) {
                $total += $lesson->durationSec;
            }
        }

        return $total;
    }
}
