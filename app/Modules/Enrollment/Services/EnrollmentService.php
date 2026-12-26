<?php

declare(strict_types=1);

namespace App\Modules\Enrollment\Services;

use App\Modules\Billing\DTO\Order\OrderPaidItemDTO;
use App\Modules\Catalog\Contracts\CourseDirectoryContract;
use App\Modules\Enrollment\Contracts\EnrollmentContract;
use App\Modules\Enrollment\Enums\EnrollmentSourceEnum;
use App\Modules\Enrollment\Events\EnrollmentCreatedEvent;
use App\Modules\Enrollment\Events\EnrollmentRevokedEvent;
use App\Modules\Enrollment\Models\Enrollment;
use App\Modules\Enrollment\Repositories\EnrollmentRepository;
use Closure;
use DateTimeInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Payments and refunds come through a queue: repeated, late and in any order.
 * Whatever the order, a refunded item never leaves the course open and a paid one is never lost.
 */
final readonly class EnrollmentService implements EnrollmentContract
{
    private const int MAX_ATTEMPTS = 3;

    public function __construct(
        private EnrollmentRepository $repository,
        private CourseDirectoryContract $courseDirectoryContract,
    ) {}

    public function hasAccess(int $userId, int $courseId): bool
    {
        return $this->hasAccessToAny($userId, [$courseId]);
    }

    public function hasAccessToAny(int $userId, array $courseIds): bool
    {
        return $this->repository->hasActiveAny($userId, $courseIds);
    }

    /**
     * Enrolls the student in a free course. A student who already has access, bought or free, gets the enrollment
     * they have, whatever has happened to the course since.
     *
     * @return Enrollment|null null when there is no such course or it is not published: the two look the same,
     *                         so that drafts are not revealed
     *
     * @throws ValidationException when the course is paid or belongs to the user
     */
    public function enroll(int $userId, string $courseUuid): ?Enrollment
    {
        $courseId = $this->courseDirectoryContract->findIdByUuid($courseUuid);

        if ($courseId === null) {
            return null;
        }

        $active = $this->repository->findOneActive($userId, $courseId);

        if ($active !== null) {
            return $active;
        }

        $courseDTO = $this->courseDirectoryContract->findOneById($courseId);

        if ($courseDTO === null || ! $courseDTO->isPublished() || $courseDTO->publishedVersionId === null) {
            return null;
        }

        if (! $courseDTO->isFree()) {
            throw ValidationException::withMessages(['course' => 'This course is paid, it needs a checkout.']);
        }

        if ($courseDTO->isOwnedBy($userId)) {
            throw ValidationException::withMessages(['course' => 'This course is your own.']);
        }

        return $this->enrollForFree($userId, $courseId, $courseDTO->publishedVersionId);
    }

    /**
     * Opens the course of a paid order item. Does nothing when the item is already known, also as a refunded one.
     */
    public function grant(int $userId, OrderPaidItemDTO $itemDTO, DateTimeInterface $paidAt): void
    {
        $this->applyInTransaction(function () use ($userId, $itemDTO, $paidAt): void {
            // Locked before the item is looked up: a parallel run may be turning this very row into the purchase.
            $active = $this->repository->findOneActiveForUpdate($userId, $itemDTO->courseId);

            if ($this->repository->hasOrderItem($itemDTO->orderItemId)) {
                return;
            }

            if ($active?->source === EnrollmentSourceEnum::FREE) {
                $this->repository->convertToPurchase($active, $itemDTO->orderItemId, $itemDTO->courseVersionId, $paidAt);

                return;
            }

            $purchase = $this->makePurchase($userId, $itemDTO, $paidAt);

            // Billing sells a course again only after a refund, so of two purchases the one with the smaller item id
            // has been refunded, even if the event about it is still on its way.
            if ($active !== null && $active->order_item_id > $itemDTO->orderItemId) {
                $this->repository->revoke($purchase);

                return;
            }

            if ($active !== null) {
                $this->close($active);
            }

            $this->repository->store($purchase);
            event(new EnrollmentCreatedEvent($purchase->id, $purchase->user_id, $purchase->course_id));
        });
    }

    /**
     * Closes the course of a refunded order item. A refund that came before its payment is stored as a revoked
     * enrollment, so that the late payment does not open the course.
     */
    public function revoke(int $userId, OrderPaidItemDTO $itemDTO): void
    {
        $this->applyInTransaction(function () use ($userId, $itemDTO): void {
            $enrollment = $this->repository->findOneByOrderItemIdForUpdate($itemDTO->orderItemId);

            if ($enrollment === null) {
                // The refund does not say when the order was paid, and nothing reads that date of a revoked row.
                $this->repository->revoke($this->makePurchase($userId, $itemDTO, now()));

                return;
            }

            if ($enrollment->revoked_at === null) {
                $this->close($enrollment);
            }
        });
    }

    private function enrollForFree(int $userId, int $courseId, int $courseVersionId): Enrollment
    {
        return $this->applyInTransaction(function () use ($userId, $courseId, $courseVersionId): Enrollment {
            // A parallel request or a payment may have opened the course in the meantime.
            $active = $this->repository->findOneActive($userId, $courseId);

            if ($active !== null) {
                return $active;
            }

            $enrollment = new Enrollment([
                'user_id' => $userId,
                'course_id' => $courseId,
                'course_version_id' => $courseVersionId,
                'source' => EnrollmentSourceEnum::FREE,
                'enrolled_at' => now(),
            ]);

            $this->repository->store($enrollment);
            event(new EnrollmentCreatedEvent($enrollment->id, $enrollment->user_id, $enrollment->course_id));

            return $enrollment;
        });
    }

    private function close(Enrollment $enrollment): void
    {
        $this->repository->revoke($enrollment);
        event(new EnrollmentRevokedEvent($enrollment->id, $enrollment->user_id, $enrollment->course_id));
    }

    private function makePurchase(int $userId, OrderPaidItemDTO $itemDTO, DateTimeInterface $enrolledAt): Enrollment
    {
        return new Enrollment([
            'user_id' => $userId,
            'course_id' => $itemDTO->courseId,
            'course_version_id' => $itemDTO->courseVersionId,
            'source' => EnrollmentSourceEnum::PURCHASE,
            'order_item_id' => $itemDTO->orderItemId,
            'enrolled_at' => $enrolledAt,
        ]);
    }

    /**
     * A row that does not exist yet cannot be locked, so two parallel runs may both try to insert it. The unique
     * indexes (one per order item, one active per course) stop the second one; by then the first has committed,
     * and a new attempt sees its row and decides again.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $apply
     * @return TResult
     */
    private function applyInTransaction(Closure $apply): mixed
    {
        return retry(
            self::MAX_ATTEMPTS,
            static fn () => DB::transaction($apply),
            when: static fn (Throwable $exception): bool => $exception instanceof UniqueConstraintViolationException,
        );
    }
}
