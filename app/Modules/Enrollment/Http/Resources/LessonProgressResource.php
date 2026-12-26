<?php

declare(strict_types=1);

namespace App\Modules\Enrollment\Http\Resources;

use App\Modules\Enrollment\Models\LessonProgress;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class LessonProgressResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var LessonProgress $progress */
        $progress = $this->resource;

        return [
            'watched_sec' => $progress->watched_sec,
            'completed_at' => $progress->completed_at?->toIso8601String(),
        ];
    }
}
