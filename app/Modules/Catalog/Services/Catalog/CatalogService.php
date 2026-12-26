<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Services\Catalog;

use App\Modules\Catalog\Contracts\CourseDirectoryContract;
use App\Modules\Catalog\DTO\Course\CourseFilterDTO;
use App\Modules\Catalog\DTO\Course\CourseStructureDTO;
use App\Modules\Catalog\Models\Course;
use App\Modules\Catalog\Repositories\CourseRepository;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;

/**
 * Public catalog for students: courses on sale only.
 */
final readonly class CatalogService
{
    /**
     * Part of every list cache key. flush() bumps it, so old keys are never read again and expire by TTL
     * (works with any cache store: database / file have no tags).
     */
    private const string CACHE_VERSION_KEY = 'catalog:version';

    public function __construct(
        private CourseRepository $repository,
        private CourseDirectoryContract $courseDirectoryContract,
    ) {}

    /**
     * Cached per filters + page for catalog.cache.ttl seconds.
     *
     * @return LengthAwarePaginator<int, Course>
     */
    public function findAll(CourseFilterDTO $filter): LengthAwarePaginator
    {
        $page = Paginator::resolveCurrentPage();
        $key = sprintf(
            'catalog:v%d:list:%s:page:%d',
            $this->cacheVersion(),
            hash('xxh128', (string) json_encode($filter->toArray())),
            $page,
        );

        // Plain rows, not the paginator of models: cache.serializable_classes does not let objects out of the cache.
        ['total' => $total, 'rows' => $rows] = Cache::remember(
            $key,
            Config::integer('catalog.cache.ttl'),
            function () use ($filter): array {
                $courses = $this->repository->findPublished($filter);

                return [
                    'total' => $courses->total(),
                    'rows' => array_map(static fn (Course $course): array => $course->getAttributes(), array_values($courses->items())),
                ];
            },
        );

        return (new LengthAwarePaginator(
            Course::hydrate($rows),
            $total,
            $filter->perPage,
            $page,
            ['path' => Paginator::resolveCurrentPath()],
        ))->withQueryString();
    }

    public function findOneBySlug(string $slug): ?Course
    {
        return $this->repository->findPublishedBySlug($slug);
    }

    /**
     * What a student gets by enrolling now: the version on sale, not the lessons the author is editing.
     */
    public function getStructure(Course $course): ?CourseStructureDTO
    {
        return $course->published_version_id !== null
            ? $this->courseDirectoryContract->getPublishedStructure($course->id, $course->published_version_id)
            : null;
    }

    /**
     * Call when a published course changes: approved, archived, edited or deleted.
     */
    public function flush(): void
    {
        Cache::add(self::CACHE_VERSION_KEY, 1);
        Cache::increment(self::CACHE_VERSION_KEY);
    }

    private function cacheVersion(): int
    {
        $version = Cache::get(self::CACHE_VERSION_KEY, 1);

        return is_numeric($version) ? (int) $version : 1;
    }
}
