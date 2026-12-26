<?php

declare(strict_types=1);

namespace App\Modules\Enrollment\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * How far a student has got in one lesson. No row until the lesson is started.
 * The key is (enrollment_id, lesson_id) and Eloquent has no composite keys, so rows are written only by the queries
 * of LessonProgressRepository, never with save().
 *
 * @property int $enrollment_id
 * @property int $lesson_id Lesson of the student's version, it may no longer exist in the catalog
 * @property int $watched_sec Reported by the player, only grows
 * @property Carbon|null $completed_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
final class LessonProgress extends Model
{
    public $incrementing = false;

    protected $table = 'lesson_progress';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'watched_sec' => 'integer',
            'completed_at' => 'datetime',
        ];
    }
}
