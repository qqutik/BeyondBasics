<?php

declare(strict_types=1);

namespace App\Modules\Enrollment\Models;

use App\Modules\Enrollment\Enums\EnrollmentSourceEnum;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A student's access to one course. At most one is active per student and course: buying a refunded course again
 * makes a new row. user_id, course_id, course_version_id and order_item_id are DB-level FKs only:
 * no Eloquent relations across modules.
 *
 * @property int $id
 * @property int $user_id
 * @property int $course_id
 * @property int $course_version_id The version the student sees, later edits of the course do not change it
 * @property EnrollmentSourceEnum $source
 * @property int|null $order_item_id Billing order item, null for a free enrollment
 * @property Carbon $enrolled_at Lessons with a delay open counting from here
 * @property Carbon|null $revoked_at null while the student has access
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
#[Fillable(['user_id', 'course_id', 'course_version_id', 'source', 'order_item_id', 'enrolled_at'])]
#[Hidden(['id', 'user_id', 'order_item_id'])]
final class Enrollment extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'source' => EnrollmentSourceEnum::class,
            'enrolled_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }
}
