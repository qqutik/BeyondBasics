<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Services;

use App\Modules\Catalog\Contracts\CourseDirectoryContract;
use App\Modules\Catalog\DTO\Course\CourseDirectoryDTO;
use App\Modules\Catalog\DTO\Course\CoursePriceDTO;
use App\Modules\Catalog\DTO\Course\CourseStructureDTO;
use App\Modules\Catalog\Models\Course;
use App\Modules\Catalog\Models\CourseVersion;
use App\Modules\Catalog\Repositories\CourseRepository;
use App\Modules\Catalog\Repositories\CourseVersionRepository;
use App\Shared\ValueObjects\Money;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;

/**
 * Implementation of the public Catalog contract. Maps models to DTOs at the module boundary.
 */
final readonly class CourseDirectoryService implements CourseDirectoryContract
{
    public function __construct(
        private CourseRepository $courseRepository,
        private CourseVersionRepository $courseVersionRepository,
    ) {}

    public function findOneById(int $courseId): ?CourseDirectoryDTO
    {
        $course = $this->courseRepository->findOneById($courseId);

        return $course !== null ? $this->toDTO($course) : null;
    }

    public function findIdByUuid(string $uuid): ?int
    {
        return $this->courseRepository->findIdByUuid($uuid);
    }

    public function findMany(array $courseIds): array
    {
        return $courseIds !== []
            ? $this->toDTOs($this->courseRepository->findManyByIds(array_values(array_unique($courseIds))))
            : [];
    }

    public function findManyWithDeleted(array $courseIds): array
    {
        return $courseIds !== []
            ? $this->toDTOs($this->courseRepository->findManyByIdsWithDeleted(array_values(array_unique($courseIds))))
            : [];
    }

    public function getPrice(int $courseId): ?CoursePriceDTO
    {
        $course = $this->courseRepository->findOneById($courseId);

        return $course !== null ? new CoursePriceDTO(Money::of($course->price, $course->currency)) : null;
    }

    public function getPublishedStructure(int $courseId, int $versionId): ?CourseStructureDTO
    {
        // A plain array, not the DTO: cache.serializable_classes does not let objects out of the cache.
        $structure = Cache::remember(
            "catalog:structure:{$courseId}:{$versionId}",
            Config::integer('catalog.cache.structure_ttl'),
            function () use ($courseId, $versionId): ?array {
                $version = $this->courseVersionRepository->findOneOfCourse($courseId, $versionId);

                return $version !== null ? $this->toStructure($version)->toArray() : null;
            },
        );

        return $structure !== null ? CourseStructureDTO::fromSnapshot($structure) : null;
    }

    public function getLessonIds(array $versionIds): array
    {
        return $versionIds !== []
            ? $this->courseVersionRepository->findLessonIds(array_values(array_unique($versionIds)))
            : [];
    }

    public function getLessonBody(int $courseId, int $versionId, int $lessonId): ?string
    {
        return $this->courseVersionRepository->findLessonBody($courseId, $versionId, $lessonId);
    }

    private function toDTO(Course $course): CourseDirectoryDTO
    {
        return new CourseDirectoryDTO(
            id: $course->id,
            uuid: $course->uuid,
            authorId: $course->user_id,
            categoryId: $course->category_id,
            slug: $course->slug,
            title: $course->title,
            status: $course->status,
            price: $course->price,
            currency: $course->currency,
            publishedVersionId: $course->published_version_id,
            publishedAt: $course->published_at?->toDateTimeImmutable(),
        );
    }

    /**
     * @param  Collection<int, Course>  $courses
     * @return array<int, CourseDirectoryDTO>
     */
    private function toDTOs(Collection $courses): array
    {
        return $courses
            ->mapWithKeys(fn (Course $course): array => [$course->id => $this->toDTO($course)])
            ->all();
    }

    private function toStructure(CourseVersion $version): CourseStructureDTO
    {
        return CourseStructureDTO::fromSnapshot([
            ...$version->snapshot,
            'course_id' => $version->course_id,
            'version_id' => $version->id,
            'version' => $version->version,
            'published_at' => $version->published_at->toIso8601String(),
        ]);
    }
}
