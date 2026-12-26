<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Contracts;

use App\Modules\Catalog\DTO\Course\CourseDirectoryDTO;
use App\Modules\Catalog\DTO\Course\CoursePriceDTO;
use App\Modules\Catalog\DTO\Course\CourseStructureDTO;

/**
 * The only way other modules (Billing, Enrollment, Reviews...) read courses.
 * Returns DTOs, never models: callers cannot lazy-load relations or save a Catalog model.
 */
interface CourseDirectoryContract
{
    /**
     * null when the course does not exist or was deleted.
     */
    public function findOneById(int $courseId): ?CourseDirectoryDTO;

    /**
     * The id behind a public uuid, also of a deleted course: its students keep the access.
     * Whether the course is on sale is a separate question: check findOneById()->isPublished().
     */
    public function findIdByUuid(string $uuid): ?int;

    /**
     * Missing ids are skipped, no exception.
     *
     * @param  list<int>  $courseIds
     * @return array<int, CourseDirectoryDTO> keyed by course id
     */
    public function findMany(array $courseIds): array;

    /**
     * Same as findMany(), but deleted courses are found too: they stay in the lists of their students.
     *
     * @param  list<int>  $courseIds
     * @return array<int, CourseDirectoryDTO> keyed by course id
     */
    public function findManyWithDeleted(array $courseIds): array;

    /**
     * Current price in minor units. null when the course does not exist.
     * Whether the course can be bought at all is a separate question: check findOneById()->isPublished().
     */
    public function getPrice(int $courseId): ?CoursePriceDTO;

    /**
     * Structure of a published version (the snapshot a student bought).
     * Works even after the course was deleted or edited: the snapshot never changes.
     * null when the version does not exist or belongs to another course.
     * Cached and without the texts of the lessons, so it is cheap to call on every request: see getLessonBody().
     */
    public function getPublishedStructure(int $courseId, int $versionId): ?CourseStructureDTO;

    /**
     * The lessons of several published versions in one query, for lists: see getPublishedStructure() for one course.
     * Works for deleted courses too. Missing versions are skipped, no exception.
     *
     * @param  list<int>  $versionIds
     * @return array<int, list<int>> lesson ids keyed by version id
     */
    public function getLessonIds(array $versionIds): array;

    /**
     * The text of one lesson of a published version. Whether the student may read it is up to the caller.
     * null when the lesson has no text, or there is no such lesson in the version, or no such version of the course.
     */
    public function getLessonBody(int $courseId, int $versionId, int $lessonId): ?string;
}
