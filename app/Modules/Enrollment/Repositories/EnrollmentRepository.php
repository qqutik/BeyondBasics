<?php

declare(strict_types=1);

namespace App\Modules\Enrollment\Repositories;

use App\Modules\Enrollment\DTO\Enrollment\EnrollmentFilterDTO;
use App\Modules\Enrollment\Enums\EnrollmentSourceEnum;
use App\Modules\Enrollment\Models\Enrollment;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;

final readonly class EnrollmentRepository
{
    /**
     * Enrollments that give access now, newest first.
     *
     * @return LengthAwarePaginator<int, Enrollment>
     */
    public function findAllActive(int $userId, EnrollmentFilterDTO $filterDTO): LengthAwarePaginator
    {
        return Enrollment::query()
            ->where('user_id', $userId)
            ->whereNull('revoked_at')
            ->orderByDesc('enrolled_at')
            ->orderByDesc('id')
            ->paginate($filterDTO->perPage)
            ->withQueryString();
    }

    /**
     * The enrollment that gives access now, null when there is none or it was revoked.
     */
    public function findOneActive(int $userId, int $courseId): ?Enrollment
    {
        return $this->activeQuery($userId, $courseId)->first();
    }

    /**
     * The same enrollment, locked until the end of the transaction. Call it inside one.
     */
    public function findOneActiveForUpdate(int $userId, int $courseId): ?Enrollment
    {
        return $this->activeQuery($userId, $courseId)->lockForUpdate()->first();
    }

    /**
     * The same enrollment, locked against another completion and a refund. Call it inside a transaction.
     * NO KEY, unlike lockForUpdate(): the first insert of a progress row takes a share lock of its enrollment for the FK,
     * and together with this lock and the completion of the same lesson that would be a deadlock.
     */
    public function findOneActiveForCompletion(int $userId, int $courseId): ?Enrollment
    {
        return $this->activeQuery($userId, $courseId)->lock('for no key update')->first();
    }

    /**
     * @param  list<int>  $courseIds
     */
    public function hasActiveAny(int $userId, array $courseIds): bool
    {
        return Enrollment::query()
            ->where('user_id', $userId)
            ->whereIn('course_id', $courseIds)
            ->whereNull('revoked_at')
            ->exists();
    }

    /**
     * The enrollment of the order item, active or revoked, locked until the end of the transaction. Call it inside one.
     */
    public function findOneByOrderItemIdForUpdate(int $orderItemId): ?Enrollment
    {
        return Enrollment::query()->where('order_item_id', $orderItemId)->lockForUpdate()->first();
    }

    /**
     * Whether the order item has an enrollment, active or revoked.
     */
    public function hasOrderItem(int $orderItemId): bool
    {
        return Enrollment::query()->where('order_item_id', $orderItemId)->exists();
    }

    public function store(Enrollment $enrollment): void
    {
        $enrollment->save();
    }

    /**
     * The row stays, and the progress with it. enrolled_at may only move back:
     * lessons that are already open must not close because the student has paid.
     */
    public function convertToPurchase(Enrollment $enrollment, int $orderItemId, int $courseVersionId, DateTimeInterface $paidAt): void
    {
        $enrollment->update([
            'source' => EnrollmentSourceEnum::PURCHASE,
            'order_item_id' => $orderItemId,
            'course_version_id' => $courseVersionId,
            'enrolled_at' => $enrollment->enrolled_at->min($paidAt),
        ]);
    }

    public function complete(Enrollment $enrollment): void
    {
        $enrollment->completed_at = now();
        $enrollment->save();
    }

    /**
     * Also stores a new enrollment that must never give access.
     */
    public function revoke(Enrollment $enrollment): void
    {
        $enrollment->revoked_at = now();
        $enrollment->save();
    }

    /**
     * @return Builder<Enrollment>
     */
    private function activeQuery(int $userId, int $courseId): Builder
    {
        return Enrollment::query()
            ->where('user_id', $userId)
            ->where('course_id', $courseId)
            ->whereNull('revoked_at');
    }
}
