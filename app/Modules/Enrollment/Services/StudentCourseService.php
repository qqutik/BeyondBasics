<?php

declare(strict_types=1);

namespace App\Modules\Enrollment\Services;

use App\Modules\Catalog\Contracts\CourseDirectoryContract;
use App\Modules\Catalog\DTO\Course\CourseDirectoryDTO;
use App\Modules\Catalog\DTO\Course\CourseStructureDTO;
use App\Modules\Catalog\DTO\Course\CourseStructureLessonDTO;
use App\Modules\Enrollment\DTO\Enrollment\EnrollmentFilterDTO;
use App\Modules\Enrollment\DTO\Lesson\StudentLessonDTO;
use App\Modules\Enrollment\Exceptions\LessonLockedException;
use App\Modules\Enrollment\Models\Enrollment;
use App\Modules\Enrollment\Repositories\EnrollmentRepository;
use Illuminate\Pagination\LengthAwarePaginator;
use LogicException;

/**
 * What a student sees of their courses: always the version they enrolled in, also when the course was edited,
 * archived or deleted later. Who gets access and who loses it is decided in EnrollmentService.
 */
final readonly class StudentCourseService
{
    public function __construct(
        private EnrollmentRepository $enrollmentRepository,
        private CourseDirectoryContract $courseDirectoryContract,
    ) {}

    /**
     * @return LengthAwarePaginator<int, Enrollment>
     */
    public function findAll(int $userId, EnrollmentFilterDTO $filterDTO): LengthAwarePaginator
    {
        return $this->enrollmentRepository->findAllActive($userId, $filterDTO);
    }

    /**
     * null when there is no such course or the student has no access to it now: the two look the same.
     */
    public function findOneByCourseUuid(int $userId, string $courseUuid): ?Enrollment
    {
        $courseId = $this->courseDirectoryContract->findIdByUuid($courseUuid);

        return $courseId !== null ? $this->enrollmentRepository->findOneActive($userId, $courseId) : null;
    }

    /**
     * @param  list<Enrollment>  $enrollments
     * @return array<int, CourseDirectoryDTO> keyed by course id
     */
    public function getCourses(array $enrollments): array
    {
        return $this->courseDirectoryContract->findManyWithDeleted(
            array_map(static fn (Enrollment $enrollment): int => $enrollment->course_id, $enrollments),
        );
    }

    public function getStructure(Enrollment $enrollment): CourseStructureDTO
    {
        return $this->courseDirectoryContract->getPublishedStructure($enrollment->course_id, $enrollment->course_version_id)
            ?? throw new LogicException("Enrollment {$enrollment->id} has a version of another course.");
    }

    /**
     * null when the student has no access to the course or the lesson is not in their version.
     *
     * @throws LessonLockedException when the lesson opens later
     */
    public function findLesson(int $userId, string $courseUuid, int $lessonId): ?StudentLessonDTO
    {
        $enrollment = $this->findOneByCourseUuid($userId, $courseUuid);

        if ($enrollment === null) {
            return null;
        }

        $lessonDTO = $this->findOpenLesson($enrollment, $lessonId);

        if ($lessonDTO === null) {
            return null;
        }

        return new StudentLessonDTO(
            lesson: $lessonDTO,
            body: $this->courseDirectoryContract->getLessonBody($enrollment->course_id, $enrollment->course_version_id, $lessonId),
        );
    }

    /**
     * null when the lesson is not in the student's version.
     *
     * @throws LessonLockedException when the lesson opens later
     */
    public function findOpenLesson(Enrollment $enrollment, int $lessonId): ?CourseStructureLessonDTO
    {
        $lessonDTO = $this->getStructure($enrollment)->findLesson($lessonId);

        if ($lessonDTO === null) {
            return null;
        }

        $unlocksAt = $enrollment->lessonUnlocksAt($lessonDTO);

        if ($unlocksAt !== null && ! $enrollment->isLessonUnlocked($lessonDTO)) {
            throw new LessonLockedException($unlocksAt);
        }

        return $lessonDTO;
    }
}
