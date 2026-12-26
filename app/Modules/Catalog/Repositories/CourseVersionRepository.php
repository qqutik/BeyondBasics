<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Repositories;

use App\Modules\Catalog\Models\Course;
use App\Modules\Catalog\Models\CourseVersion;

final class CourseVersionRepository
{
    /**
     * A version only if it belongs to the given course: a foreign version id gives null.
     */
    public function findOneOfCourse(int $courseId, int $versionId): ?CourseVersion
    {
        return CourseVersion::query()
            ->where('course_id', $courseId)
            ->whereKey($versionId)
            ->first();
    }

    /**
     * Postgres picks the lesson out of the snapshot: the texts of the whole course are not loaded for one of them.
     */
    public function findLessonBody(int $courseId, int $versionId, int $lessonId): ?string
    {
        $body = CourseVersion::query()
            ->where('course_id', $courseId)
            ->whereKey($versionId)
            ->selectRaw("jsonb_path_query_first(snapshot, ?::jsonpath, jsonb_build_object('id', ?::bigint)) #>> '{}' as body", [
                '$.sections[*].lessons[*] ? (@.id == $id).body',
                $lessonId,
            ])
            ->value('body');

        return is_string($body) ? $body : null;
    }

    /**
     * Postgres picks the ids out of the snapshots: the texts of whole courses are not loaded for a list.
     *
     * @param  list<int>  $versionIds
     * @return array<int, list<int>> keyed by version id
     */
    public function findLessonIds(array $versionIds): array
    {
        $versions = CourseVersion::query()
            ->whereKey($versionIds)
            ->select('id')
            ->selectRaw("jsonb_path_query_array(snapshot, '$.sections[*].lessons[*].id') as lesson_ids")
            ->withCasts(['lesson_ids' => 'array'])
            ->get();

        $lessonIds = [];

        foreach ($versions as $version) {
            $ids = $version->getAttribute('lesson_ids');
            $lessonIds[$version->id] = array_values(array_filter(is_array($ids) ? $ids : [], is_int(...)));
        }

        return $lessonIds;
    }

    private function getNextVersionNumber(Course $course): int
    {
        $max = $course->versions()->max('version');

        return (is_numeric($max) ? (int) $max : 0) + 1;
    }

    /**
     * @param  array<string, mixed>  $snapshot
     */
    public function create(Course $course, array $snapshot): CourseVersion
    {
        $version = new CourseVersion;
        $version->course_id = $course->id;
        $version->version = $this->getNextVersionNumber($course);
        $version->snapshot = $snapshot;
        $version->published_at = now();
        $version->save();

        return $version;
    }
}
