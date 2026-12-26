<?php

declare(strict_types=1);

use App\Modules\Catalog\Contracts\CourseDirectoryContract;
use App\Modules\Catalog\Enums\Course\CourseStatusEnum;
use App\Modules\Catalog\Enums\Lesson\LessonTypeEnum;
use App\Modules\Catalog\Models\Course;
use App\Modules\Catalog\Models\CourseVersion;
use App\Modules\Identity\Models\User;
use App\Shared\Enums\CurrencyEnum;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

function directory(): CourseDirectoryContract
{
    return app(CourseDirectoryContract::class);
}

/**
 * A published course with one version whose snapshot has 2 sections / 3 lessons.
 *
 * @return array{course: Course, version: CourseVersion}
 */
function publishedCourseFixture(string $slug = 'directory-course'): array
{
    $course = Course::query()->create([
        'user_id' => User::factory()->create()->id, 'slug' => $slug, 'title' => 'Directory course',
        'price' => 2999, 'currency' => CurrencyEnum::EUR,
    ]);

    $version = new CourseVersion([
        'course_id' => $course->id,
        'published_at' => now(),
        'snapshot' => [
            'title' => 'Directory course v1',
            'sections' => [
                ['id' => 1, 'position' => 1, 'title' => 'Intro', 'lessons' => [
                    ['id' => 10, 'position' => 1, 'type' => 'video', 'title' => 'Welcome', 'body' => null, 'media_id' => null, 'duration_sec' => 120, 'is_preview' => true, 'unlock_after_days' => null],
                    ['id' => 11, 'position' => 2, 'type' => 'text', 'title' => 'Setup', 'body' => '## Setup', 'media_id' => null, 'duration_sec' => 300, 'is_preview' => false, 'unlock_after_days' => 7],
                ]],
                ['id' => 2, 'position' => 2, 'title' => 'Main', 'lessons' => [
                    ['id' => 12, 'position' => 1, 'type' => 'quiz', 'title' => 'Quiz', 'body' => null, 'media_id' => null, 'duration_sec' => 60, 'is_preview' => false, 'unlock_after_days' => null],
                ]],
            ],
        ],
    ]);
    $version->version = 1;
    $version->save();

    $course->status = CourseStatusEnum::PUBLISHED;
    $course->published_version_id = $version->id;
    $course->published_at = now();
    $course->save();

    return ['course' => $course, 'version' => $version];
}

it('returns a course as a DTO', function () {
    ['course' => $course, 'version' => $version] = publishedCourseFixture();

    $dto = directory()->findOneById($course->id);

    expect($dto)->not->toBeNull()
        ->and($dto?->id)->toBe($course->id)
        ->and($dto?->uuid)->toBe($course->uuid)
        ->and($dto?->authorId)->toBe($course->user_id)
        ->and($dto?->status)->toBe(CourseStatusEnum::PUBLISHED)
        ->and($dto?->publishedVersionId)->toBe($version->id)
        ->and($dto?->isPublished())->toBeTrue()
        ->and($dto?->isFree())->toBeFalse();
});

it('returns null for a missing or deleted course', function () {
    ['course' => $course] = publishedCourseFixture();
    $course->delete();

    expect(directory()->findOneById($course->id))->toBeNull()
        ->and(directory()->findOneById(999999))->toBeNull();
});

it('finds the id by uuid, also of a deleted course', function () {
    ['course' => $course] = publishedCourseFixture('first');
    ['course' => $deleted] = publishedCourseFixture('second');
    $deleted->delete();

    expect(directory()->findIdByUuid($course->uuid))->toBe($course->id)
        ->and(directory()->findIdByUuid($deleted->uuid))->toBe($deleted->id)
        ->and(directory()->findIdByUuid('00000000-0000-4000-8000-000000000000'))->toBeNull();
});

it('finds many courses keyed by id and skips missing ones', function () {
    ['course' => $first] = publishedCourseFixture('first');
    ['course' => $second] = publishedCourseFixture('second');

    $found = directory()->findMany([$second->id, $first->id, $first->id, 999999]);

    expect(array_keys($found))->toEqualCanonicalizing([$first->id, $second->id])
        ->and($found[$first->id]->slug)->toBe('first')
        ->and(directory()->findMany([]))->toBe([]);
});

it('finds deleted courses too when asked for them', function () {
    ['course' => $course] = publishedCourseFixture('first');
    ['course' => $deleted] = publishedCourseFixture('second');
    $deleted->delete();

    $found = directory()->findManyWithDeleted([$course->id, $deleted->id, $deleted->id, 999999]);

    expect(array_keys($found))->toEqualCanonicalizing([$course->id, $deleted->id])
        ->and($found[$deleted->id]->slug)->toBe('second')
        ->and(array_keys(directory()->findMany([$course->id, $deleted->id])))->toBe([$course->id])
        ->and(directory()->findManyWithDeleted([]))->toBe([]);
});

it('returns the price in minor units with the currency', function () {
    ['course' => $course] = publishedCourseFixture();

    $price = directory()->getPrice($course->id);

    expect($price?->price->amount())->toBe(2999)
        ->and($price?->price->currency())->toBe(CurrencyEnum::EUR)
        ->and($price?->isFree())->toBeFalse()
        ->and($price?->formatted())->toBe('€29.99')
        ->and(directory()->getPrice(999999))->toBeNull();
});

it('returns the published structure from the snapshot', function () {
    ['course' => $course, 'version' => $version] = publishedCourseFixture();

    $structure = directory()->getPublishedStructure($course->id, $version->id);

    expect($structure?->version)->toBe(1)
        ->and($structure?->title)->toBe('Directory course v1')
        ->and($structure?->sections)->toHaveCount(2)
        ->and($structure?->sections[0]->lessons)->toHaveCount(2)
        ->and($structure?->totalDurationSec())->toBe(480);

    $setup = $structure?->findLesson(11);

    expect($setup?->type)->toBe(LessonTypeEnum::TEXT)
        ->and($setup?->unlockAfterDays)->toBe(7)
        ->and($structure?->findLesson(10)?->isPreview)->toBeTrue();
});

it('keeps the structure available after the course is deleted', function () {
    ['course' => $course, 'version' => $version] = publishedCourseFixture();
    $course->delete();

    expect(directory()->getPublishedStructure($course->id, $version->id))->not->toBeNull();
});

it('does not return a version of another course', function () {
    ['version' => $version] = publishedCourseFixture('owner');
    ['course' => $other] = publishedCourseFixture('other');

    expect(directory()->getPublishedStructure($other->id, $version->id))->toBeNull();
});

it('serves the structure from a real cache store, without the texts of the lessons', function () {
    // The array store of the tests keeps objects as they are, the real ones do not let them out.
    Config::set('cache.default', 'database');
    ['course' => $course, 'version' => $version] = publishedCourseFixture();

    $loaded = directory()->getPublishedStructure($course->id, $version->id);
    DB::enableQueryLog();
    $cached = directory()->getPublishedStructure($course->id, $version->id);
    $queries = implode("\n", array_column(DB::getQueryLog(), 'query'));
    $stored = DB::table('cache')->where('key', 'like', '%catalog:structure:%')->pluck('value')->implode('');

    expect($cached)->toEqual($loaded)
        ->and($cached?->publishedAt->getTimestamp())->toBe($version->published_at->getTimestamp())
        ->and($queries)->toContain('cache')
        ->and($queries)->not->toContain('course_versions')
        ->and($stored)->toContain('Setup')
        ->and($stored)->not->toContain('## Setup');
});

it('returns the lesson ids of several versions in one query, also of a deleted course', function () {
    ['course' => $course, 'version' => $version] = publishedCourseFixture('first');
    ['course' => $deleted, 'version' => $deletedVersion] = publishedCourseFixture('second');
    $deleted->delete();
    $nextVersion = publishVersion($course, [['id' => 12], ['id' => 20]]);
    $emptyVersionId = (int) sellableCourse()->published_version_id;

    DB::enableQueryLog();
    $lessonIds = directory()->getLessonIds([$version->id, $deletedVersion->id, $nextVersion->id, $nextVersion->id, $emptyVersionId, 999999]);

    expect(DB::getQueryLog())->toHaveCount(1)
        ->and($lessonIds)->toEqual([
            $version->id => [10, 11, 12],
            $deletedVersion->id => [10, 11, 12],
            $nextVersion->id => [12, 20],
            $emptyVersionId => [],
        ])
        ->and(directory()->getLessonIds([]))->toBe([]);
});

it('returns the text of one lesson of the version', function () {
    ['course' => $course, 'version' => $version] = publishedCourseFixture('owner');
    ['course' => $other] = publishedCourseFixture('other');

    expect(directory()->getLessonBody($course->id, $version->id, 11))->toBe('## Setup')
        ->and(directory()->getLessonBody($course->id, $version->id, 10))->toBeNull()
        ->and(directory()->getLessonBody($course->id, $version->id, 999))->toBeNull()
        ->and(directory()->getLessonBody($other->id, $version->id, 11))->toBeNull();
});
