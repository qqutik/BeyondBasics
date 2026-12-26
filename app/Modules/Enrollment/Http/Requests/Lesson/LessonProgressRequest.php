<?php

declare(strict_types=1);

namespace App\Modules\Enrollment\Http\Requests\Lesson;

use App\Modules\Enrollment\DTO\Lesson\WatchedLessonDTO;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Config;

/**
 * POST /api/me/courses/{uuid}/lessons/{lessonId}/progress { watched_sec: 95 }
 */
final class LessonProgressRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Auth::check();
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'watched_sec' => ['required', 'integer', 'min:0', 'max:'.Config::integer('enrollment.progress.max_watched_sec')],
        ];
    }

    public function toDTO(string $courseUuid, int $lessonId): WatchedLessonDTO
    {
        $userId = Auth::id();

        return new WatchedLessonDTO(
            userId: is_numeric($userId) ? (int) $userId : 0,
            courseUuid: $courseUuid,
            lessonId: $lessonId,
            watchedSec: $this->integer('watched_sec'),
        );
    }
}
