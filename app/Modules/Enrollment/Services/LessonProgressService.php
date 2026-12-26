<?php

declare(strict_types=1);

namespace App\Modules\Enrollment\Services;

use App\Modules\Catalog\Contracts\CourseDirectoryContract;
use App\Modules\Catalog\DTO\Course\CourseStructureLessonDTO;
use App\Modules\Catalog\Enums\Lesson\LessonTypeEnum;
use App\Modules\Enrollment\DTO\Lesson\WatchedLessonDTO;
use App\Modules\Enrollment\Events\CourseCompletedEvent;
use App\Modules\Enrollment\Events\LessonCompletedEvent;
use App\Modules\Enrollment\Exceptions\LessonLockedException;
use App\Modules\Enrollment\Models\Enrollment;
use App\Modules\Enrollment\Models\LessonProgress;
use App\Modules\Enrollment\Repositories\EnrollmentRepository;
use App\Modules\Enrollment\Repositories\LessonProgressRepository;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

/**
 * The student's way through the lessons of their version, up to the completion of the course.
 */
final readonly class LessonProgressService
{
    public function __construct(
        private LessonProgressRepository $lessonProgressRepository,
        private EnrollmentRepository $enrollmentRepository,
        private StudentCourseService $studentCourseService,
        private CourseDirectoryContract $courseDirectoryContract,
    ) {}

    /**
     * Saves how much was watched and completes a video that was watched almost to the end.
     * Does not lock the enrollment: this runs every few seconds for everyone who is watching.
     *
     * @return LessonProgress|null null when the student has no access to the course or the lesson is not in their version
     *
     * @throws LessonLockedException when the lesson opens later
     */
    public function saveWatched(WatchedLessonDTO $watchedLessonDTO): ?LessonProgress
    {
        $enrollment = $this->studentCourseService->findOneByCourseUuid($watchedLessonDTO->userId, $watchedLessonDTO->courseUuid);

        if ($enrollment === null) {
            return null;
        }

        $lessonDTO = $this->studentCourseService->findOpenLesson($enrollment, $watchedLessonDTO->lessonId);

        if ($lessonDTO === null) {
            return null;
        }

        $progress = $this->lessonProgressRepository->saveWatched(
            $enrollment->id,
            $lessonDTO->id,
            // 0 means that the duration is not known.
            $lessonDTO->durationSec > 0
                ? min($watchedLessonDTO->watchedSec, $lessonDTO->durationSec)
                : $watchedLessonDTO->watchedSec,
        );

        return $progress->completed_at === null && $this->isWatchedToTheEnd($lessonDTO, $progress->watched_sec)
            ? $this->complete($watchedLessonDTO->userId, $watchedLessonDTO->courseUuid, $lessonDTO->id)
            : $progress;
    }

    /**
     * Completes the lesson, and the course with its last one. Safe to repeat.
     *
     * @return LessonProgress|null null when the student has no access to the course or the lesson is not in their version
     *
     * @throws LessonLockedException when the lesson opens later
     */
    public function complete(int $userId, string $courseUuid, int $lessonId): ?LessonProgress
    {
        $courseId = $this->courseDirectoryContract->findIdByUuid($courseUuid);

        if ($courseId === null) {
            return null;
        }

        return DB::transaction(function () use ($userId, $courseId, $lessonId): ?LessonProgress {
            // Two requests that complete the last two lessons would not see each other and leave the course unfinished.
            $enrollment = $this->enrollmentRepository->findOneActiveForCompletion($userId, $courseId);

            if ($enrollment === null || $this->studentCourseService->findOpenLesson($enrollment, $lessonId) === null) {
                return null;
            }

            if ($this->lessonProgressRepository->complete($enrollment->id, $lessonId)) {
                event(new LessonCompletedEvent($enrollment->id, $enrollment->user_id, $enrollment->course_id, $lessonId));
            }

            if ($enrollment->completed_at === null && $this->hasCompletedEveryLesson($enrollment)) {
                $this->enrollmentRepository->complete($enrollment);
                event(new CourseCompletedEvent($enrollment->id, $enrollment->user_id, $enrollment->course_id));
            }

            return $this->lessonProgressRepository->getOne($enrollment->id, $lessonId);
        });
    }

    private function isWatchedToTheEnd(CourseStructureLessonDTO $lessonDTO, int $watchedSec): bool
    {
        return $lessonDTO->type === LessonTypeEnum::VIDEO
            && $lessonDTO->durationSec > 0
            && $watchedSec * 100 >= $lessonDTO->durationSec * Config::integer('enrollment.progress.completed_percent');
    }

    /**
     * Only the lessons of the current version count: a free enrollment that became a purchase may have changed it.
     */
    private function hasCompletedEveryLesson(Enrollment $enrollment): bool
    {
        $lessonIds = $this->studentCourseService->getStructure($enrollment)->lessonIds();

        return $this->lessonProgressRepository->countCompleted($enrollment->id, $lessonIds) === count($lessonIds);
    }
}
