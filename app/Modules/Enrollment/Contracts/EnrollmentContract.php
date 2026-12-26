<?php

declare(strict_types=1);

namespace App\Modules\Enrollment\Contracts;

/**
 * The only way other modules (Billing, Reviews...) ask who has access to a course.
 * The access follows a payment or a refund through a queue, so it may be a moment behind them.
 */
interface EnrollmentContract
{
    /**
     * Whether the student has access now, bought or free.
     */
    public function hasAccess(int $userId, int $courseId): bool;

    /**
     * Whether the student has access to at least one of the courses, in one query.
     *
     * @param  list<int>  $courseIds
     */
    public function hasAccessToAny(int $userId, array $courseIds): bool;
}
