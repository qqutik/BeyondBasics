<?php

declare(strict_types=1);

use App\Modules\Enrollment\Enums\EnrollmentSourceEnum;
use App\Modules\Enrollment\Models\Enrollment;
use App\Modules\Enrollment\Repositories\EnrollmentRepository;
use Illuminate\Database\QueryException;

it('does not mass-assign revoked_at', function () {
    expect(new Enrollment(['revoked_at' => now()])->revoked_at)->toBeNull();
});

it('allows only one active enrollment per student and course', function () {
    $first = enrollment();

    enrollment(['user_id' => $first->user_id, 'course_id' => $first->course_id]);
})->throws(QueryException::class, 'enrollments_one_active_per_course');

it('finds only the active enrollment of the student in the course', function () {
    $revoked = enrollment(isRevoked: true);
    $active = enrollment(['user_id' => $revoked->user_id, 'course_id' => $revoked->course_id]);
    $otherStudent = enrollment(['course_id' => $revoked->course_id], isRevoked: true);
    $repository = app(EnrollmentRepository::class);

    expect($repository->findOneActive($active->user_id, $active->course_id)?->id)->toBe($active->id)
        ->and($repository->findOneActive($otherStudent->user_id, $active->course_id))->toBeNull()
        ->and($repository->findOneActive($active->user_id, enrollment()->course_id))->toBeNull();
});

it('opens a course once per order item, even after it was revoked', function () {
    $item = billingOrderItem(billingOrder());
    $purchase = ['source' => EnrollmentSourceEnum::PURCHASE, 'order_item_id' => $item->id];
    enrollment($purchase, isRevoked: true);

    enrollment($purchase);
})->throws(QueryException::class, 'enrollments_order_item_id_unique');

it('rejects a purchase without an order item', function () {
    enrollment(['source' => EnrollmentSourceEnum::PURCHASE]);
})->throws(QueryException::class, 'enrollments_purchase_has_order_item');

it('rejects a free enrollment with an order item', function () {
    enrollment(['order_item_id' => billingOrderItem(billingOrder())->id]);
})->throws(QueryException::class, 'enrollments_purchase_has_order_item');

it('rejects an enrollment revoked before it began', function () {
    $enrollment = enrollment();

    DB::table('enrollments')->where('id', $enrollment->id)
        ->update(['revoked_at' => $enrollment->enrolled_at->subSecond()]);
})->throws(QueryException::class, 'enrollments_revoked_after_enrolled');

it('does not let a record used by an enrollment be hard-deleted', function () {
    $enrollment = enrollment();

    DB::table('course_versions')->where('id', $enrollment->course_version_id)->delete();
})->throws(QueryException::class, 'enrollments_course_version_id_foreign');

it('keeps the enrollment tables reversible', function () {
    $path = 'app/Modules/Enrollment/Database/Migrations';

    Artisan::call('migrate:rollback', ['--path' => $path]);
    expect(Schema::hasTable('enrollments'))->toBeFalse();

    Artisan::call('migrate', ['--path' => $path]);
    expect(Schema::hasTable('enrollments'))->toBeTrue();
});
