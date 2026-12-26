<?php

declare(strict_types=1);

use App\Modules\Catalog\Enums\Course\CourseStatusEnum;
use App\Modules\Catalog\Models\Course;
use App\Modules\Enrollment\Enums\EnrollmentSourceEnum;
use App\Modules\Enrollment\Events\EnrollmentCreatedEvent;
use App\Modules\Enrollment\Models\Enrollment;
use App\Modules\Identity\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

use function Pest\Laravel\freezeSecond;
use function Pest\Laravel\postJson;
use function Pest\Laravel\travel;

/**
 * @return TestResponse<JsonResponse>
 */
function enrollInCourse(User $student, string $courseUuid): TestResponse
{
    $headers = bearer(jwtGuard()->login($student));
    // Forget the user set by login(), so the request authenticates only with its token.
    app('auth')->forgetGuards();

    return postJson("/api/courses/{$courseUuid}/enroll", [], $headers);
}

it('requires a login', function () {
    $course = sellableCourse(['price' => 0]);

    postJson("/api/courses/{$course->uuid}/enroll")->assertUnauthorized();

    expect(Enrollment::query()->count())->toBe(0);
});

it('enrolls the student in the published version of a free course with 201', function () {
    freezeSecond();
    $course = sellableCourse(['price' => 0]);
    $student = User::factory()->create();
    Event::fake([EnrollmentCreatedEvent::class]);

    enrollInCourse($student, $course->uuid)
        ->assertCreated()
        ->assertExactJson(['data' => ['source' => 'free', 'enrolled_at' => now()->toIso8601String()]]);

    $enrollment = Enrollment::query()->sole();

    expect($enrollment->user_id)->toBe($student->id)
        ->and($enrollment->course_id)->toBe($course->id)
        ->and($enrollment->course_version_id)->toBe($course->published_version_id)
        ->and($enrollment->source)->toBe(EnrollmentSourceEnum::FREE)
        ->and($enrollment->order_item_id)->toBeNull()
        ->and($enrollment->revoked_at)->toBeNull();

    Event::assertDispatchedTimes(EnrollmentCreatedEvent::class, 1);
    Event::assertDispatched(EnrollmentCreatedEvent::class, static fn (EnrollmentCreatedEvent $event): bool => $event->enrollmentId === $enrollment->id
        && $event->userId === $student->id
        && $event->courseId === $course->id);
});

it('returns the same enrollment with 200 when the student enrolls again', function () {
    freezeSecond();
    $course = sellableCourse(['price' => 0]);
    $student = User::factory()->create();
    $enrolledAt = now()->toIso8601String();
    Event::fake([EnrollmentCreatedEvent::class]);

    enrollInCourse($student, $course->uuid)->assertCreated();
    travel(1)->hours();
    enrollInCourse($student, $course->uuid)
        ->assertOk()
        ->assertExactJson(['data' => ['source' => 'free', 'enrolled_at' => $enrolledAt]]);

    expect(Enrollment::query()->count())->toBe(1);
    Event::assertDispatchedTimes(EnrollmentCreatedEvent::class, 1);
});

it('returns the purchase with 200 when the student has bought the course', function () {
    $order = billingOrder();
    $item = billingOrderItem($order);
    $purchase = enrollment([
        'user_id' => $order->user_id,
        'course_id' => $item->course_id,
        'course_version_id' => $item->course_version_id,
        'source' => EnrollmentSourceEnum::PURCHASE,
        'order_item_id' => $item->id,
    ]);
    $course = Course::query()->whereKey($item->course_id)->sole();

    enrollInCourse(User::query()->whereKey($order->user_id)->sole(), $course->uuid)
        ->assertOk()
        ->assertJsonPath('data.source', 'purchase');

    expect(Enrollment::query()->sole()->id)->toBe($purchase->id);
});

it('returns the enrollment with 200 when the course has been archived or deleted since', function (bool $isDeleted) {
    $course = sellableCourse(['price' => 0]);
    $student = User::factory()->create();
    enrollment(['user_id' => $student->id, 'course_id' => $course->id]);

    if ($isDeleted) {
        $course->delete();
    } else {
        $course->status = CourseStatusEnum::ARCHIVED;
        $course->save();
    }

    enrollInCourse($student, $course->uuid)->assertOk();

    expect(Enrollment::query()->sole()->revoked_at)->toBeNull();
})->with(['archived' => false, 'deleted' => true]);

it('opens a free course again with 201 after the previous access was revoked', function () {
    $course = sellableCourse(['price' => 0]);
    $student = User::factory()->create();
    enrollment(['user_id' => $student->id, 'course_id' => $course->id], isRevoked: true);

    enrollInCourse($student, $course->uuid)->assertCreated();

    expect(Enrollment::query()->whereNull('revoked_at')->count())->toBe(1)
        ->and(Enrollment::query()->count())->toBe(2);
});

it('answers 404 for a course that is not published', function (CourseStatusEnum $status) {
    $course = sellableCourse(['price' => 0], $status);

    enrollInCourse(User::factory()->create(), $course->uuid)->assertNotFound();

    expect(Enrollment::query()->count())->toBe(0);
})->with([
    'draft' => CourseStatusEnum::DRAFT,
    'review' => CourseStatusEnum::REVIEW,
    'declined' => CourseStatusEnum::DECLINED,
    'archived' => CourseStatusEnum::ARCHIVED,
]);

it('answers 404 for a deleted course', function () {
    $course = sellableCourse(['price' => 0]);
    $course->delete();

    enrollInCourse(User::factory()->create(), $course->uuid)->assertNotFound();

    expect(Enrollment::query()->count())->toBe(0);
});

it('answers 404 for an unknown course and for a malformed uuid', function () {
    $student = User::factory()->create();

    enrollInCourse($student, (string) Str::uuid())->assertNotFound();
    enrollInCourse($student, 'not-a-uuid')->assertNotFound();
});

it('does not reveal with a 422 that an unpublished course exists', function () {
    $author = User::factory()->create();
    $paidDraft = sellableCourse(status: CourseStatusEnum::DRAFT);
    $ownDraft = sellableCourse(['price' => 0, 'user_id' => $author->id], CourseStatusEnum::DRAFT);

    enrollInCourse($author, $paidDraft->uuid)->assertNotFound();
    enrollInCourse($author, $ownDraft->uuid)->assertNotFound();
});

it('refuses a paid course with 422', function () {
    $course = sellableCourse(['price' => 1]);

    enrollInCourse(User::factory()->create(), $course->uuid)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['course' => 'This course is paid, it needs a checkout.']);

    expect(Enrollment::query()->count())->toBe(0);
});

it('refuses the author of the course with 422', function () {
    $author = User::factory()->create();
    $course = sellableCourse(['price' => 0, 'user_id' => $author->id]);

    enrollInCourse($author, $course->uuid)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['course' => 'This course is your own.']);

    expect(Enrollment::query()->count())->toBe(0);
});

it('limits enrollments per user', function () {
    $course = sellableCourse(['price' => 0]);
    $student = User::factory()->create();

    for ($i = 0; $i < 10; $i++) {
        enrollInCourse($student, $course->uuid)->assertSuccessful();
    }

    enrollInCourse($student, $course->uuid)->assertTooManyRequests();
    enrollInCourse(User::factory()->create(), $course->uuid)->assertCreated();
});
