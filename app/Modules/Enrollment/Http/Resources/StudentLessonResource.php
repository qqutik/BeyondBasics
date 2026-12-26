<?php

declare(strict_types=1);

namespace App\Modules\Enrollment\Http\Resources;

use App\Modules\Enrollment\DTO\Lesson\StudentLessonDTO;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An open lesson with its text. A video has no link and no media id here: links are given out by Media.
 */
final class StudentLessonResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var StudentLessonDTO $studentLessonDTO */
        $studentLessonDTO = $this->resource;
        $lessonDTO = $studentLessonDTO->lesson;

        return [
            'id' => $lessonDTO->id,
            'title' => $lessonDTO->title,
            'type' => $lessonDTO->type,
            'duration_sec' => $lessonDTO->durationSec,
            'is_preview' => $lessonDTO->isPreview,
            'body' => $studentLessonDTO->body,
        ];
    }
}
