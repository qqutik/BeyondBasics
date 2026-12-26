<?php

declare(strict_types=1);

use App\Modules\Billing\Enums\OrderStatusEnum;
use App\Modules\Catalog\Enums\Course\CourseStatusEnum;
use App\Modules\Catalog\Models\Course;
use App\Modules\Enrollment\Enums\EnrollmentSourceEnum;
use App\Modules\Enrollment\Events\EnrollmentCreatedEvent;
use App\Modules\Enrollment\Events\EnrollmentRevokedEvent;
use App\Modules\Enrollment\Models\Enrollment;
use App\Modules\Enrollment\Services\EnrollmentService;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

it('opens the course once when one payment is handled several times at the same moment', function () {
    $order = billingOrder(status: OrderStatusEnum::SUCCESS);
    $itemDTO = billingOrderItem($order)->toPaidItemDTO($order->currency);
    $userId = $order->user_id;

    $created = sumOfParallelRuns(8, static function () use ($userId, $itemDTO): int {
        $created = 0;
        Event::listen(EnrollmentCreatedEvent::class, static function () use (&$created): void {
            $created++;
        });

        app(EnrollmentService::class)->grant($userId, $itemDTO, now());

        return $created;
    });

    expect($created)->toBe(1)
        ->and(Enrollment::query()->sole()->revoked_at)->toBeNull();
});

it('turns a free enrollment into one purchase when the payment is handled several times at the same moment', function () {
    $order = billingOrder(status: OrderStatusEnum::SUCCESS);
    $itemDTO = billingOrderItem($order)->toPaidItemDTO($order->currency);
    $userId = $order->user_id;
    $free = enrollment(['user_id' => $userId, 'course_id' => $itemDTO->courseId, 'course_version_id' => $itemDTO->courseVersionId]);

    $finished = sumOfParallelRuns(8, static function () use ($userId, $itemDTO): int {
        app(EnrollmentService::class)->grant($userId, $itemDTO, now());

        return 1;
    });

    $purchase = Enrollment::query()->sole();
    expect($finished)->toBe(8)
        ->and($purchase->id)->toBe($free->id)
        ->and($purchase->source)->toBe(EnrollmentSourceEnum::PURCHASE)
        ->and($purchase->revoked_at)->toBeNull();
});

it('leaves the course closed when its payment and its refund are handled at the same moment', function () {
    $order = billingOrder(status: OrderStatusEnum::REFUNDED);
    $itemDTO = billingOrderItem($order)->toPaidItemDTO($order->currency);
    $userId = $order->user_id;

    $finished = sumOfParallelRuns(8, static function () use ($userId, $itemDTO): int {
        // The sequence of the barrier gives every worker its own number: half of them pay, half refund.
        $isPayment = DB::scalar("SELECT nextval('test_barrier') % 2") === 0;
        $service = app(EnrollmentService::class);
        $isPayment ? $service->grant($userId, $itemDTO, now()) : $service->revoke($userId, $itemDTO);

        return 1;
    });

    expect($finished)->toBe(8)
        ->and(Enrollment::query()->sole()->revoked_at)->not->toBeNull();
});

it('keeps the new purchase open when the refund of the previous one is handled at the same moment', function () {
    $order = billingOrder(status: OrderStatusEnum::REFUNDED);
    $refundedDTO = billingOrderItem($order)->toPaidItemDTO($order->currency);
    $userId = $order->user_id;
    $currentDTO = billingOrderItem(
        billingOrder(['user_id' => $userId], OrderStatusEnum::SUCCESS),
        ['course_id' => $refundedDTO->courseId, 'course_version_id' => $refundedDTO->courseVersionId],
    )->toPaidItemDTO($order->currency);
    app(EnrollmentService::class)->grant($userId, $refundedDTO, now());

    $revoked = sumOfParallelRuns(8, static function () use ($userId, $refundedDTO, $currentDTO): int {
        $revoked = 0;
        Event::listen(EnrollmentRevokedEvent::class, static function () use (&$revoked): void {
            $revoked++;
        });

        $isPayment = DB::scalar("SELECT nextval('test_barrier') % 2") === 0;
        $service = app(EnrollmentService::class);
        $isPayment ? $service->grant($userId, $currentDTO, now()) : $service->revoke($userId, $refundedDTO);

        return $revoked;
    });

    expect($revoked)->toBe(1)
        ->and(Enrollment::query()->count())->toBe(2)
        ->and(Enrollment::query()->whereNull('revoked_at')->sole()->order_item_id)->toBe($currentDTO->orderItemId);
});

it('enrolls once when a student sends several requests for a free course at the same moment', function () {
    $courseUuid = sellableCourse(['price' => 0])->uuid;
    $userId = User::factory()->create()->id;

    $results = sumOfParallelRuns(8, static function () use ($userId, $courseUuid): int {
        $created = 0;
        Event::listen(EnrollmentCreatedEvent::class, static function () use (&$created): void {
            $created++;
        });

        $enrollment = app(EnrollmentService::class)->enroll($userId, $courseUuid);

        // 100 for every event, 1 for every request that got an enrollment.
        return $created * 100 + ($enrollment !== null ? 1 : 0);
    });

    expect($results)->toBe(108)
        ->and(Enrollment::query()->sole()->source)->toBe(EnrollmentSourceEnum::FREE);
});

it('keeps the purchase when a payment and a free enrollment come at the same moment', function () {
    // The course became free after the student had paid for it.
    $order = billingOrder(status: OrderStatusEnum::SUCCESS);
    $item = billingOrderItem($order);
    $itemDTO = $item->toPaidItemDTO($order->currency);
    $userId = $order->user_id;

    $course = Course::query()->whereKey($item->course_id)->sole();
    $course->price = 0;
    $course->status = CourseStatusEnum::PUBLISHED;
    $course->published_version_id = $item->course_version_id;
    $course->save();
    $courseUuid = $course->uuid;

    $finished = sumOfParallelRuns(8, static function () use ($userId, $itemDTO, $courseUuid): int {
        $isPayment = DB::scalar("SELECT nextval('test_barrier') % 2") === 0;

        if ($isPayment) {
            app(EnrollmentService::class)->grant($userId, $itemDTO, now());

            return 1;
        }

        return app(EnrollmentService::class)->enroll($userId, $courseUuid) !== null ? 1 : 0;
    });

    $enrollment = Enrollment::query()->sole();

    expect($finished)->toBe(8)
        ->and($enrollment->source)->toBe(EnrollmentSourceEnum::PURCHASE)
        ->and($enrollment->order_item_id)->toBe($item->id)
        ->and($enrollment->revoked_at)->toBeNull();
});
