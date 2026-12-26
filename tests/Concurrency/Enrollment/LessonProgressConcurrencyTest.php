<?php

declare(strict_types=1);

use App\Modules\Enrollment\DTO\Lesson\WatchedLessonDTO;
use App\Modules\Enrollment\Events\CourseCompletedEvent;
use App\Modules\Enrollment\Events\LessonCompletedEvent;
use App\Modules\Enrollment\Models\Enrollment;
use App\Modules\Enrollment\Models\LessonProgress;
use App\Modules\Enrollment\Services\LessonProgressService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

it('completes the course once when its last lessons are completed at the same moment', function () {
    ['student' => $student, 'course' => $course] = studentOfCourse(array_fill(0, 8, []));
    $userId = $student->id;
    $courseUuid = $course->uuid;

    $results = sumOfParallelRuns(8, static function () use ($userId, $courseUuid): int {
        $completed = 0;
        Event::listen(CourseCompletedEvent::class, static function () use (&$completed): void {
            $completed++;
        });

        // The sequence of the barrier gives every worker its own number: each completes its own lesson.
        $number = DB::scalar("SELECT nextval('test_barrier') % 8 + 1");
        $progress = app(LessonProgressService::class)->complete($userId, $courseUuid, is_int($number) ? $number : 0);

        // 100 for every event, 1 for every completed lesson.
        return $completed * 100 + ($progress !== null ? 1 : 0);
    });

    expect($results)->toBe(108)
        ->and(Enrollment::query()->sole()->completed_at)->not->toBeNull();
});

it('completes a lesson once, without a deadlock, while the player reports the progress of it', function () {
    ['student' => $student, 'course' => $course] = studentOfCourse(array_fill(0, 30, ['type' => 'video', 'duration_sec' => 100]));
    $userId = $student->id;
    $courseUuid = $course->uuid;

    $results = sumOfParallelRuns(8, static function () use ($userId, $courseUuid): int {
        $completed = 0;
        Event::listen(LessonCompletedEvent::class, static function () use (&$completed): void {
            $completed++;
        });
        $isPlayer = DB::scalar("SELECT nextval('test_barrier') % 2") === 0;
        $service = app(LessonProgressService::class);

        // Many first reports in a row: the deadlock needs the row of the progress to be new.
        foreach (range(1, 30) as $lessonId) {
            $isPlayer
                ? $service->saveWatched(new WatchedLessonDTO($userId, $courseUuid, $lessonId, 50))
                : $service->complete($userId, $courseUuid, $lessonId);
        }

        return $completed;
    });

    expect($results)->toBe(30)
        ->and(LessonProgress::query()->whereNotNull('completed_at')->where('watched_sec', 50)->count())->toBe(30);
});
