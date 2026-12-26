<?php

declare(strict_types=1);

namespace App\Modules\Enrollment\Repositories;

use App\Modules\Enrollment\Models\LessonProgress;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final readonly class LessonProgressRepository
{
    public function getOne(int $enrollmentId, int $lessonId): LessonProgress
    {
        return $this->lessonQuery($enrollmentId, $lessonId)->firstOrFail();
    }

    /**
     * One atomic statement: a late or repeated report never takes the progress back.
     */
    public function saveWatched(int $enrollmentId, int $lessonId, int $watchedSec): LessonProgress
    {
        LessonProgress::query()->upsert(
            [['enrollment_id' => $enrollmentId, 'lesson_id' => $lessonId, 'watched_sec' => $watchedSec]],
            ['enrollment_id', 'lesson_id'],
            ['watched_sec' => DB::raw('greatest(lesson_progress.watched_sec, excluded.watched_sec)')],
        );

        return $this->getOne($enrollmentId, $lessonId);
    }

    /**
     * @return bool whether the lesson has been completed by this very call, true only once per lesson
     */
    public function complete(int $enrollmentId, int $lessonId): bool
    {
        $now = now();
        $inserted = LessonProgress::query()->insertOrIgnore([
            'enrollment_id' => $enrollmentId,
            'lesson_id' => $lessonId,
            'completed_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $inserted === 1
            || $this->lessonQuery($enrollmentId, $lessonId)->whereNull('completed_at')->update(['completed_at' => $now]) === 1;
    }

    /**
     * @param  list<int>  $lessonIds
     */
    public function countCompleted(int $enrollmentId, array $lessonIds): int
    {
        return LessonProgress::query()
            ->where('enrollment_id', $enrollmentId)
            ->whereIn('lesson_id', $lessonIds)
            ->whereNotNull('completed_at')
            ->count();
    }

    /**
     * @return Builder<LessonProgress>
     */
    private function lessonQuery(int $enrollmentId, int $lessonId): Builder
    {
        return LessonProgress::query()
            ->where('enrollment_id', $enrollmentId)
            ->where('lesson_id', $lessonId);
    }
}
