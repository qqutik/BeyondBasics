<?php

declare(strict_types=1);

namespace App\Modules\Enrollment\Repositories;

use App\Modules\Enrollment\Models\Enrollment;

final readonly class EnrollmentRepository
{
    /**
     * The enrollment that gives access now, null when there is none or it was revoked.
     */
    public function findOneActive(int $userId, int $courseId): ?Enrollment
    {
        return Enrollment::query()
            ->where('user_id', $userId)
            ->where('course_id', $courseId)
            ->whereNull('revoked_at')
            ->first();
    }
}
