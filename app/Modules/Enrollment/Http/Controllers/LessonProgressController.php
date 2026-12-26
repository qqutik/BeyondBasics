<?php

declare(strict_types=1);

namespace App\Modules\Enrollment\Http\Controllers;

use App\Modules\Enrollment\Http\Requests\Lesson\LessonProgressRequest;
use App\Modules\Enrollment\Http\Resources\LessonProgressResource;
use App\Modules\Enrollment\Services\LessonProgressService;
use Illuminate\Support\Facades\Auth;

final readonly class LessonProgressController
{
    public function __construct(private LessonProgressService $service) {}

    /**
     * Called by the player every 10-15 seconds.
     */
    public function store(LessonProgressRequest $request, string $uuid, int $lessonId): LessonProgressResource
    {
        $progress = $this->service->saveWatched($request->toDTO($uuid, $lessonId));

        abort_if($progress === null, 404);

        return new LessonProgressResource($progress);
    }

    public function complete(string $uuid, int $lessonId): LessonProgressResource
    {
        $progress = $this->service->complete($this->getUserId(), $uuid, $lessonId);

        abort_if($progress === null, 404);

        return new LessonProgressResource($progress);
    }

    /**
     * Same as in Catalog: the guard returns int|string|null, the routes guarantee a logged-in user.
     */
    private function getUserId(): int
    {
        $id = Auth::id();

        return is_numeric($id) ? (int) $id : 0;
    }
}
