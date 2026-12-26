<?php

declare(strict_types=1);

use App\Modules\Billing\Enums\OrderStatusEnum;
use App\Modules\Catalog\Models\Course;
use App\Modules\Enrollment\Events\CourseCompletedEvent;
use App\Modules\Enrollment\Events\LessonCompletedEvent;
use App\Modules\Enrollment\Models\Enrollment;
use App\Modules\Enrollment\Models\LessonProgress;
use App\Modules\Enrollment\Services\EnrollmentService;
use App\Modules\Identity\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

use function Pest\Laravel\postJson;
use function Pest\Laravel\travelTo;

/**
 * @param  array<string, mixed>  $data
 * @return TestResponse<JsonResponse>
 */
function postAsStudent(User $student, string $path, array $data = []): TestResponse
{
    $headers = bearer(jwtGuard()->login($student));
    // Forget the user set by login(), so the request authenticates only with its token.
    app('auth')->forgetGuards();

    return postJson('/api/me/courses/'.$path, $data, $headers);
}

/**
 * @return TestResponse<JsonResponse>
 */
function watchLesson(User $student, Course $course, int $lessonId, int $watchedSec): TestResponse
{
    return postAsStudent($student, "{$course->uuid}/lessons/{$lessonId}/progress", ['watched_sec' => $watchedSec]);
}

/**
 * @return TestResponse<JsonResponse>
 */
function completeLesson(User $student, Course $course, int $lessonId): TestResponse
{
    return postAsStudent($student, "{$course->uuid}/lessons/{$lessonId}/complete");
}

/**
 * The student pays for the version of the course that is on sale now.
 */
function buyCourse(User $student, Course $course): void
{
    $order = billingOrder(['user_id' => $student->id], OrderStatusEnum::SUCCESS);
    $item = billingOrderItem($order, ['course_id' => $course->id, 'course_version_id' => $course->published_version_id]);

    app(EnrollmentService::class)->grant($student->id, $item->toPaidItemDTO($order->currency), now());
}

it('requires a login', function () {
    ['course' => $course] = studentOfCourse([[]]);

    postJson("/api/me/courses/{$course->uuid}/lessons/1/progress", ['watched_sec' => 1])->assertUnauthorized();
    postJson("/api/me/courses/{$course->uuid}/lessons/1/complete")->assertUnauthorized();
});

describe('progress', function () {
    it('saves how much was watched and never takes it back', function () {
        ['student' => $student, 'course' => $course] = studentOfCourse([['type' => 'video', 'duration_sec' => 300], []]);

        watchLesson($student, $course, 1, 30)->assertOk()->assertExactJson(['data' => ['watched_sec' => 30, 'completed_at' => null]]);
        watchLesson($student, $course, 1, 45)->assertOk()->assertJsonPath('data.watched_sec', 45);
        watchLesson($student, $course, 1, 15)->assertOk()->assertJsonPath('data.watched_sec', 45);

        $progress = LessonProgress::query()->sole();
        expect($progress->lesson_id)->toBe(1)
            ->and($progress->enrollment_id)->toBe(Enrollment::query()->sole()->id)
            ->and($progress->watched_sec)->toBe(45);
    });

    it('cuts the watched time to the duration of the lesson', function () {
        ['student' => $student, 'course' => $course] = studentOfCourse([['type' => 'video', 'duration_sec' => 300]]);

        watchLesson($student, $course, 1, 5000)->assertOk()->assertJsonPath('data.watched_sec', 300);
    });

    it('completes a video from 90% of its duration, once', function () {
        ['student' => $student, 'course' => $course] = studentOfCourse([['type' => 'video', 'duration_sec' => 200], []]);
        Event::fake([LessonCompletedEvent::class]);

        travelTo('2026-12-02 10:00:00');
        watchLesson($student, $course, 1, 179)->assertOk()->assertJsonPath('data.completed_at', null);
        Event::assertNotDispatched(LessonCompletedEvent::class);

        watchLesson($student, $course, 1, 180)
            ->assertOk()
            ->assertExactJson(['data' => ['watched_sec' => 180, 'completed_at' => '2026-12-02T10:00:00+00:00']]);
        travelTo('2026-12-02 10:00:15');
        watchLesson($student, $course, 1, 195)
            ->assertOk()
            ->assertExactJson(['data' => ['watched_sec' => 195, 'completed_at' => '2026-12-02T10:00:00+00:00']]);
        Event::assertDispatchedTimes(LessonCompletedEvent::class, 1);
    });

    it('does not complete other lessons on its own', function (string $type, int $durationSec) {
        ['student' => $student, 'course' => $course] = studentOfCourse([['type' => $type, 'duration_sec' => $durationSec]]);

        watchLesson($student, $course, 1, 500)->assertOk()->assertJsonPath('data.completed_at', null);
    })->with([
        'video without a known duration' => ['video', 0],
        'text' => ['text', 100],
        'quiz' => ['quiz', 100],
    ]);

    it('rejects a wrong watched_sec with 422', function (mixed $watchedSec) {
        ['student' => $student, 'course' => $course] = studentOfCourse([[]]);

        postAsStudent($student, "{$course->uuid}/lessons/1/progress", ['watched_sec' => $watchedSec])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['watched_sec']);

        expect(LessonProgress::query()->count())->toBe(0);
    })->with(['missing' => null, 'negative' => -1, 'text' => 'abc', 'more than a day' => 86401]);

    it('is limited per user', function () {
        ['student' => $student, 'course' => $course] = studentOfCourse([[]]);
        $other = enrollment(['course_id' => $course->id]);

        for ($i = 0; $i < 30; $i++) {
            watchLesson($student, $course, 1, $i)->assertOk();
        }

        watchLesson($student, $course, 1, 31)->assertTooManyRequests();
        completeLesson($student, $course, 1)->assertOk();
        watchLesson(User::query()->findOrFail($other->user_id), $course, 1, 1)->assertOk();
    });
});

describe('completion of a lesson', function () {
    it('completes a lesson once and keeps what was watched', function () {
        ['student' => $student, 'course' => $course] = studentOfCourse([['type' => 'video', 'duration_sec' => 200], []]);
        $enrollment = Enrollment::query()->sole();
        Event::fake([LessonCompletedEvent::class]);
        travelTo('2026-12-02 10:00:00');
        watchLesson($student, $course, 1, 50)->assertOk();
        $expected = ['data' => ['watched_sec' => 50, 'completed_at' => '2026-12-02T10:00:00+00:00']];

        completeLesson($student, $course, 1)->assertOk()->assertExactJson($expected);
        travelTo('2026-12-02 11:00:00');
        completeLesson($student, $course, 1)->assertOk()->assertExactJson($expected);

        Event::assertDispatchedTimes(LessonCompletedEvent::class, 1);
        Event::assertDispatched(LessonCompletedEvent::class, static fn (LessonCompletedEvent $event): bool => $event->enrollmentId === $enrollment->id
            && $event->userId === $student->id
            && $event->courseId === $course->id
            && $event->lessonId === 1);
    });

    it('completes a lesson that was never reported by the player', function () {
        ['student' => $student, 'course' => $course] = studentOfCourse([[], []]);

        completeLesson($student, $course, 2)->assertOk()->assertJsonPath('data.watched_sec', 0);

        expect(LessonProgress::query()->sole()->completed_at)->not->toBeNull();
    });
});

describe('access', function () {
    it('answers 403 for a lesson that is not open yet and saves nothing', function () {
        ['student' => $student, 'course' => $course] = studentOfCourse([['type' => 'video', 'duration_sec' => 100, 'unlock_after_days' => 7]]);
        travelTo('2026-12-08 09:59:59');

        watchLesson($student, $course, 1, 100)->assertForbidden()->assertJsonPath('unlocks_at', '2026-12-08T10:00:00+00:00');
        completeLesson($student, $course, 1)->assertForbidden()->assertJsonPath('unlocks_at', '2026-12-08T10:00:00+00:00');

        expect(LessonProgress::query()->count())->toBe(0);
    });

    it('answers 404 without access or for a lesson of another version, and saves nothing', function () {
        ['student' => $student, 'course' => $course] = studentOfCourse([[]]);
        publishVersion($course, [[], ['title' => 'Added in the next version']]);
        $refunded = User::factory()->create();
        enrollment(['user_id' => $refunded->id, 'course_id' => $course->id], isRevoked: true);

        foreach (['progress', 'complete'] as $action) {
            $data = ['watched_sec' => 10];
            postAsStudent(User::factory()->create(), "{$course->uuid}/lessons/1/{$action}", $data)->assertNotFound();
            postAsStudent($refunded, "{$course->uuid}/lessons/1/{$action}", $data)->assertNotFound();
            postAsStudent($student, "{$course->uuid}/lessons/2/{$action}", $data)->assertNotFound();
            postAsStudent($student, Str::uuid()."/lessons/1/{$action}", $data)->assertNotFound();
        }

        expect(LessonProgress::query()->count())->toBe(0);
    });
});

describe('completion of the course', function () {
    it('completes the course with its last lesson, once', function () {
        ['student' => $student, 'course' => $course] = studentOfCourse([[], ['type' => 'video', 'duration_sec' => 100]]);
        $enrollment = Enrollment::query()->sole();
        Event::fake([CourseCompletedEvent::class]);

        completeLesson($student, $course, 1)->assertOk();
        expect($enrollment->refresh()->completed_at)->toBeNull();

        travelTo('2026-12-05 10:00:00');
        watchLesson($student, $course, 2, 95)->assertOk();
        travelTo('2026-12-06 10:00:00');
        completeLesson($student, $course, 1)->assertOk();
        completeLesson($student, $course, 2)->assertOk();

        expect($enrollment->refresh()->completed_at?->toDateTimeString())->toBe('2026-12-05 10:00:00');
        Event::assertDispatchedTimes(CourseCompletedEvent::class, 1);
        Event::assertDispatched(CourseCompletedEvent::class, static fn (CourseCompletedEvent $event): bool => $event->enrollmentId === $enrollment->id
            && $event->userId === $student->id
            && $event->courseId === $course->id);
    });

    // A certificate depends on this event: a listener must be able to save its job together with the completion.
    it('announces the completion of the course inside its transaction', function () {
        ['student' => $student, 'course' => $course] = studentOfCourse([[]]);
        $levels = [];
        Event::listen(CourseCompletedEvent::class, static function () use (&$levels): void {
            $levels[] = DB::transactionLevel();
        });

        completeLesson($student, $course, 1)->assertOk();

        expect($levels)->toBe([DB::transactionLevel() + 1]);
    });

    it('counts only the lessons of the new version after a free enrollment became a purchase', function () {
        ['student' => $student, 'course' => $course] = studentOfCourse([['id' => 1], ['id' => 2]]);
        completeLesson($student, $course, 1)->assertOk();
        publishVersion($course, [['id' => 2], ['id' => 3]]);
        buyCourse($student, $course);
        $enrollment = Enrollment::query()->sole();

        completeLesson($student, $course, 2)->assertOk();
        expect($enrollment->refresh()->completed_at)->toBeNull();

        completeLesson($student, $course, 3)->assertOk();
        expect($enrollment->refresh()->completed_at)->not->toBeNull();
    });

    it('completes the course on a repeated request when the new version has no other lessons left', function () {
        ['student' => $student, 'course' => $course] = studentOfCourse([['id' => 1], ['id' => 2]]);
        completeLesson($student, $course, 1)->assertOk();
        publishVersion($course, [['id' => 1]]);
        buyCourse($student, $course);

        completeLesson($student, $course, 1)->assertOk();

        expect(Enrollment::query()->sole()->completed_at)->not->toBeNull();
    });

    it('keeps the course completed when the purchase brings new lessons', function () {
        ['student' => $student, 'course' => $course] = studentOfCourse([['id' => 1]]);
        travelTo('2026-12-02 10:00:00');
        completeLesson($student, $course, 1)->assertOk();
        publishVersion($course, [['id' => 1], ['id' => 2]]);
        Event::fake([CourseCompletedEvent::class]);

        travelTo('2026-12-03 10:00:00');
        buyCourse($student, $course);
        completeLesson($student, $course, 2)->assertOk();

        expect(Enrollment::query()->sole()->completed_at?->toDateTimeString())->toBe('2026-12-02 10:00:00');
        Event::assertNotDispatched(CourseCompletedEvent::class);
    });

    it('starts from zero after a refund and a new purchase', function () {
        ['student' => $student, 'course' => $course] = studentOfCourse([['id' => 1], ['id' => 2]]);
        completeLesson($student, $course, 1)->assertOk();
        $first = Enrollment::query()->sole();
        $first->revoked_at = now();
        $first->save();
        buyCourse($student, $course);

        completeLesson($student, $course, 2)->assertOk();

        $second = Enrollment::query()->whereNull('revoked_at')->sole();
        expect($second->completed_at)->toBeNull()
            ->and(LessonProgress::query()->where('enrollment_id', $second->id)->pluck('lesson_id')->all())->toBe([2])
            ->and(LessonProgress::query()->where('enrollment_id', $first->id)->pluck('lesson_id')->all())->toBe([1]);
    });
});
