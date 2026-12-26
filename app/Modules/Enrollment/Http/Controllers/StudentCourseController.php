<?php

declare(strict_types=1);

namespace App\Modules\Enrollment\Http\Controllers;

use App\Modules\Enrollment\Http\Requests\Enrollment\EnrollmentIndexRequest;
use App\Modules\Enrollment\Http\Resources\StudentCourseResource;
use App\Modules\Enrollment\Http\Resources\StudentLessonResource;
use App\Modules\Enrollment\Models\Enrollment;
use App\Modules\Enrollment\Services\StudentCourseService;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Auth;

/**
 * The student's own courses. Authors and admins read a course through the editor in Catalog.
 */
final readonly class StudentCourseController
{
    public function __construct(private StudentCourseService $service) {}

    public function index(EnrollmentIndexRequest $request): AnonymousResourceCollection
    {
        $enrollments = $this->service->findAll($this->getUserId(), $request->toDTO());
        $items = array_values($enrollments->items());
        $courseDTOs = $this->service->getCourses($items);
        $percents = $this->service->getProgressPercents($items);

        return StudentCourseResource::collection($enrollments->through(
            static fn (Enrollment $enrollment): StudentCourseResource => (new StudentCourseResource($enrollment))
                ->withCourse($courseDTOs[$enrollment->course_id] ?? null)
                ->withProgressPercent($percents[$enrollment->id] ?? 0),
        ));
    }

    public function show(string $uuid): StudentCourseResource
    {
        $enrollment = $this->service->findOneByCourseUuid($this->getUserId(), $uuid);

        abort_if($enrollment === null, 404);

        $structureDTO = $this->service->getStructure($enrollment);
        $lessonProgress = $this->service->getLessonProgress($enrollment);

        return (new StudentCourseResource($enrollment))
            ->withCourse($this->service->getCourses([$enrollment])[$enrollment->course_id] ?? null)
            ->withProgressPercent($this->service->getProgressPercent($structureDTO, $lessonProgress))
            ->withStructure($structureDTO, $lessonProgress);
    }

    public function showLesson(string $uuid, int $lessonId): StudentLessonResource
    {
        $studentLessonDTO = $this->service->findLesson($this->getUserId(), $uuid, $lessonId);

        abort_if($studentLessonDTO === null, 404);

        return new StudentLessonResource($studentLessonDTO);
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
