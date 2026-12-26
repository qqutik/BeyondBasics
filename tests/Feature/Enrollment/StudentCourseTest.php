<?php

declare(strict_types=1);

use App\Modules\Catalog\Enums\Course\CourseStatusEnum;
use App\Modules\Catalog\Enums\Lesson\LessonTypeEnum;
use App\Modules\Catalog\Models\Course;
use App\Modules\Catalog\Models\CourseVersion;
use App\Modules\Catalog\Models\Lesson;
use App\Modules\Catalog\Models\Section;
use App\Modules\Identity\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

use function Pest\Laravel\getJson;
use function Pest\Laravel\travelTo;

/**
 * @return TestResponse<JsonResponse>
 */
function getAsStudent(User $student, string $path = ''): TestResponse
{
    $headers = bearer(jwtGuard()->login($student));
    // Forget the user set by login(), so the request authenticates only with its token.
    app('auth')->forgetGuards();

    return getJson('/api/me/courses'.$path, $headers);
}

/**
 * Publishes one more version of the course with a single section.
 *
 * @param  list<array<string, mixed>>  $lessons  what differs from a plain open text lesson
 */
function publishVersion(Course $course, array $lessons): CourseVersion
{
    $version = new CourseVersion(['course_id' => $course->id, 'published_at' => now(), 'snapshot' => [
        'title' => $course->title,
        'sections' => [['id' => 1, 'position' => 1, 'title' => 'Intro', 'lessons' => array_map(
            static fn (array $lesson, int $index): array => [
                'id' => $index + 1, 'position' => $index + 1, 'type' => 'text', 'title' => 'Lesson', 'body' => 'SECRET TEXT',
                'media_id' => null, 'duration_sec' => 0, 'is_preview' => false, 'unlock_after_days' => null,
                ...$lesson,
            ],
            $lessons,
            array_keys($lessons),
        )]],
    ]]);
    $version->version = $course->versions()->count() + 1;
    $version->save();

    $course->published_version_id = $version->id;
    $course->save();

    return $version;
}

/**
 * A student enrolled at the given moment in a course with these lessons.
 *
 * @param  list<array<string, mixed>>  $lessons
 * @return array{student: User, course: Course}
 */
function studentOfCourse(array $lessons, string $enrolledAt = '2026-12-01 10:00:00'): array
{
    $course = sellableCourse(['price' => 0]);
    publishVersion($course, $lessons);
    $student = User::factory()->create();
    enrollment(['user_id' => $student->id, 'course_id' => $course->id, 'enrolled_at' => Carbon::parse($enrolledAt)]);

    return ['student' => $student, 'course' => $course];
}

it('requires a login', function () {
    ['course' => $course] = studentOfCourse([[]]);

    getJson('/api/me/courses')->assertUnauthorized();
    getJson("/api/me/courses/{$course->uuid}")->assertUnauthorized();
    getJson("/api/me/courses/{$course->uuid}/lessons/1")->assertUnauthorized();
});

describe('list', function () {
    it('lists only the courses open to the student, newest first', function () {
        $student = User::factory()->create();
        $enroll = static function (string $slug, string $enrolledAt, bool $isRevoked = false) use ($student): void {
            $course = sellableCourse(['price' => 0, 'slug' => $slug]);
            enrollment(['user_id' => $student->id, 'course_id' => $course->id, 'enrolled_at' => Carbon::parse($enrolledAt)], $isRevoked);
        };
        $enroll('newest', '2026-12-05 10:00');
        $enroll('oldest', '2026-12-01 10:00');
        $enroll('same-second-first', '2026-12-03 10:00');
        $enroll('same-second-second', '2026-12-03 10:00');
        $enroll('refunded', '2026-12-04 10:00', isRevoked: true);
        enrollment();

        getAsStudent($student)
            ->assertOk()
            ->assertJsonPath('data.*.course.slug', ['newest', 'same-second-second', 'same-second-first', 'oldest']);
    });

    it('shows a course card without its sections', function () {
        ['student' => $student, 'course' => $course] = studentOfCourse([[]]);

        getAsStudent($student)
            ->assertOk()
            ->assertJsonPath('data', [[
                'course' => ['uuid' => $course->uuid, 'slug' => $course->slug, 'title' => 'Course on sale'],
                'source' => 'free',
                'enrolled_at' => '2026-12-01T10:00:00+00:00',
            ]]);
    });

    it('keeps archived and deleted courses', function () {
        $student = User::factory()->create();
        $archived = sellableCourse(['price' => 0]);
        $deleted = sellableCourse(['price' => 0]);
        enrollment(['user_id' => $student->id, 'course_id' => $archived->id]);
        enrollment(['user_id' => $student->id, 'course_id' => $deleted->id]);
        $archived->status = CourseStatusEnum::ARCHIVED;
        $archived->save();
        $deleted->delete();

        getAsStudent($student)
            ->assertOk()
            ->assertJsonPath('data.*.course.uuid', [$deleted->uuid, $archived->uuid]);
    });

    it('is split into pages with a limit from the config', function () {
        config(['enrollment.pagination' => ['per_page' => 1, 'max_per_page' => 2]]);
        $student = User::factory()->create();
        enrollment(['user_id' => $student->id]);
        enrollment(['user_id' => $student->id]);

        getAsStudent($student)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.total', 2);
        getAsStudent($student, '?per_page=')->assertOk()->assertJsonPath('meta.per_page', 1);
        getAsStudent($student, '?per_page=2')->assertOk()->assertJsonCount(2, 'data');
        getAsStudent($student, '?per_page=3')->assertUnprocessable()->assertJsonValidationErrors(['per_page']);
    });

    it('takes the same number of queries for any number of courses', function () {
        $countQueries = static function (int $courses): int {
            $student = User::factory()->create();
            array_map(static fn () => enrollment(['user_id' => $student->id]), range(1, $courses));
            DB::flushQueryLog();
            DB::enableQueryLog();
            getAsStudent($student)->assertOk()->assertJsonCount($courses, 'data');

            return count(DB::getQueryLog());
        };

        expect($countQueries(4))->toBe($countQueries(1));
    });
});

describe('course page', function () {
    it('shows the lessons and when they open, without texts and media ids', function () {
        ['student' => $student, 'course' => $course] = studentOfCourse([
            ['title' => 'Welcome', 'type' => 'video', 'media_id' => 55, 'duration_sec' => 120, 'is_preview' => true, 'unlock_after_days' => 7],
            ['title' => 'Setup'],
            ['title' => 'Opened later', 'unlock_after_days' => 2],
            ['title' => 'Still closed', 'type' => 'quiz', 'unlock_after_days' => 7],
        ]);
        travelTo('2026-12-04 10:00:00');

        getAsStudent($student, "/{$course->uuid}")
            ->assertOk()
            ->assertExactJson(['data' => [
                'course' => ['uuid' => $course->uuid, 'slug' => $course->slug, 'title' => 'Course on sale'],
                'source' => 'free',
                'enrolled_at' => '2026-12-01T10:00:00+00:00',
                'sections' => [['title' => 'Intro', 'position' => 1, 'lessons' => [
                    ['id' => 1, 'title' => 'Welcome', 'type' => 'video', 'duration_sec' => 120, 'is_preview' => true, 'is_unlocked' => true, 'unlocks_at' => null],
                    ['id' => 2, 'title' => 'Setup', 'type' => 'text', 'duration_sec' => 0, 'is_preview' => false, 'is_unlocked' => true, 'unlocks_at' => null],
                    ['id' => 3, 'title' => 'Opened later', 'type' => 'text', 'duration_sec' => 0, 'is_preview' => false, 'is_unlocked' => true, 'unlocks_at' => '2026-12-03T10:00:00+00:00'],
                    ['id' => 4, 'title' => 'Still closed', 'type' => 'quiz', 'duration_sec' => 0, 'is_preview' => false, 'is_unlocked' => false, 'unlocks_at' => '2026-12-08T10:00:00+00:00'],
                ]]],
            ]]);
    });

    it('answers 404 without an open enrollment, the same as for an unknown course', function () {
        ['course' => $course] = studentOfCourse([[]]);
        $refunded = User::factory()->create();
        enrollment(['user_id' => $refunded->id, 'course_id' => $course->id], isRevoked: true);

        foreach (['', '/lessons/1'] as $path) {
            getAsStudent(User::factory()->create(), "/{$course->uuid}{$path}")->assertNotFound();
            getAsStudent($refunded, "/{$course->uuid}{$path}")->assertNotFound();
            getAsStudent($refunded, '/'.Str::uuid().$path)->assertNotFound();
            getAsStudent($refunded, "/not-a-uuid{$path}")->assertNotFound();
        }
    });

    it('gives the author no access by this route', function () {
        ['course' => $course] = studentOfCourse([[]]);

        getAsStudent(User::query()->findOrFail($course->user_id), "/{$course->uuid}")->assertNotFound();
    });
});

describe('lesson page', function () {
    it('shows the text of an open lesson', function () {
        ['student' => $student, 'course' => $course] = studentOfCourse([
            ['title' => 'Welcome', 'body' => 'Other text'],
            ['title' => 'Setup', 'body' => '## Setup', 'duration_sec' => 300],
        ]);

        getAsStudent($student, "/{$course->uuid}/lessons/2")
            ->assertOk()
            ->assertExactJson(['data' => [
                'id' => 2, 'title' => 'Setup', 'type' => 'text', 'duration_sec' => 300, 'is_preview' => false, 'body' => '## Setup',
            ]]);
    });

    it('does not reveal the media id of a video', function () {
        ['student' => $student, 'course' => $course] = studentOfCourse([['type' => 'video', 'media_id' => 55, 'body' => null]]);

        getAsStudent($student, "/{$course->uuid}/lessons/1")
            ->assertOk()
            ->assertJsonPath('data.body', null)
            ->assertJsonMissingPath('data.media_id');
    });

    it('opens a delayed lesson exactly after the full days since the enrollment', function () {
        ['student' => $student, 'course' => $course] = studentOfCourse([['unlock_after_days' => 7]]);
        $path = "/{$course->uuid}/lessons/1";

        travelTo('2026-12-08 09:59:59');
        getAsStudent($student, $path)
            ->assertForbidden()
            ->assertExactJson(['message' => 'This lesson is not open yet.', 'unlocks_at' => '2026-12-08T10:00:00+00:00']);

        travelTo('2026-12-08 10:00:00');
        getAsStudent($student, $path)->assertOk()->assertJsonPath('data.body', 'SECRET TEXT');
    });

    it('opens a preview at once, whatever its delay', function () {
        ['student' => $student, 'course' => $course] = studentOfCourse([['is_preview' => true, 'unlock_after_days' => 7]]);
        travelTo('2026-12-01 10:00:00');

        getAsStudent($student, "/{$course->uuid}/lessons/1")->assertOk()->assertJsonPath('data.body', 'SECRET TEXT');
    });

    it('answers 404 for a lesson that is not in the version of the student', function () {
        ['student' => $student, 'course' => $course] = studentOfCourse([[]]);
        publishVersion($course, [[], ['title' => 'Added in the next version']]);

        getAsStudent($student, "/{$course->uuid}/lessons/2")->assertNotFound();
        getAsStudent($student, "/{$course->uuid}/lessons/99999999999999999999")->assertNotFound();
    });
});

it('keeps the lessons as they were when the student enrolled', function () {
    $course = sellableCourse(['price' => 0]);
    $section = Section::query()->create(['course_id' => $course->id, 'title' => 'Intro', 'position' => 1]);
    $lesson = new Lesson(['type' => LessonTypeEnum::TEXT, 'title' => 'Original', 'body' => 'Original text']);
    $lesson->section_id = $section->id;
    $lesson->position = 1;
    $lesson->save();
    publishVersion($course, [['id' => $lesson->id, 'title' => 'Original', 'body' => 'Original text']]);
    $student = User::factory()->create();
    enrollment(['user_id' => $student->id, 'course_id' => $course->id]);

    $lesson->delete();
    publishVersion($course, [['id' => $lesson->id + 1, 'title' => 'Replacement']]);

    getAsStudent($student, "/{$course->uuid}")->assertOk()->assertJsonPath('data.sections.0.lessons.*.title', ['Original']);
    getAsStudent($student, "/{$course->uuid}/lessons/{$lesson->id}")->assertOk()->assertJsonPath('data.body', 'Original text');
});

it('keeps an archived or deleted course readable', function (bool $isDeleted) {
    ['student' => $student, 'course' => $course] = studentOfCourse([[]]);

    if ($isDeleted) {
        $course->delete();
    } else {
        $course->status = CourseStatusEnum::ARCHIVED;
        $course->save();
    }

    getAsStudent($student, "/{$course->uuid}")->assertOk()->assertJsonPath('data.course.title', 'Course on sale');
    getAsStudent($student, "/{$course->uuid}/lessons/1")->assertOk()->assertJsonPath('data.body', 'SECRET TEXT');
})->with(['archived' => false, 'deleted' => true]);
