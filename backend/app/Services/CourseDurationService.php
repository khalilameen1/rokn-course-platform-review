<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Course;
use App\Models\CourseSection;
use App\Models\Lesson;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final readonly class CourseDurationService
{
    public function __construct(
        private CourseSectionSequenceService $sectionSequence
    ) {}

    /** Verified media durations take precedence over authored estimates. */
    public function minutes(Course $course): int
    {
        $loadedSections = $course->relationLoaded('modules')
            ? $this->sectionSequence->fromModules($course->modules)
            : ($course->relationLoaded('sections') ? $course->sections : null);
        $lessonIds = $loadedSections !== null
            ? $loadedSections
                ->where('sectionable_type', Lesson::class)
                ->pluck('sectionable_id')
            : CourseSection::query()
                ->where('course_id', $course->getKey())
                ->where('sectionable_type', Lesson::class)
                ->pluck('sectionable_id');

        $lessons = $this->lessonDurationQuery()
            ->whereIn('id', $lessonIds->filter()->unique()->values())
            ->get(['id', 'duration_minutes']);

        $lessonSeconds = (int) $lessons->sum($this->lessonSeconds(...));

        return $lessonSeconds > 0 ? (int) ceil($lessonSeconds / 60) : 0;
    }

    public function attach(Course $course): Course
    {
        $course->setAttribute('duration_minutes_computed', $this->minutes($course));

        return $course;
    }

    /**
     * Attach verified durations to a catalogue page without issuing queries per course.
     *
     * @param  Collection<int, Course>  $courses
     * @return Collection<int, Course>
     */
    public function attachMany(Collection $courses): Collection
    {
        $coursesById = $courses
            ->filter(fn (Course $course): bool => $course->getKey() !== null)
            ->keyBy(fn (Course $course): int => (int) $course->getKey());

        if ($coursesById->isEmpty()) {
            return $courses;
        }

        $uniqueLessons = CourseSection::query()
            ->whereIn('course_id', $coursesById->keys())
            ->where('sectionable_type', Lesson::class)
            ->distinct()->select(['course_id', 'sectionable_id']);
        $secondsByCourse = DB::query()->fromSub($uniqueLessons, 'membership')
            ->join('lessons', 'lessons.id', '=', 'membership.sectionable_id')
            ->leftJoin('lesson_media_states as media', 'media.lesson_id', '=', 'lessons.id')
            ->groupBy('membership.course_id')->select('membership.course_id')
            ->selectRaw('SUM(CASE WHEN media.duration_seconds > 0 THEN media.duration_seconds
                WHEN lessons.duration_minutes > 0 THEN lessons.duration_minutes * 60 ELSE 0 END) AS seconds')
            ->pluck('seconds', 'course_id');

        foreach ($coursesById as $courseId => $course) {
            $seconds = (int) $secondsByCourse->get($courseId, 0);
            $course->setAttribute(
                'duration_minutes_computed',
                $seconds > 0 ? (int) ceil($seconds / 60) : 0
            );
        }

        return $courses;
    }

    private function lessonSeconds(Lesson $lesson): int
    {
        $providerSeconds = $lesson->relationLoaded('mediaState')
            ? max(0, (int) ($lesson->mediaState?->duration_seconds ?? 0))
            : 0;
        if ($providerSeconds > 0) {
            return $providerSeconds;
        }

        return max(0, (int) $lesson->duration_minutes) * 60;
    }

    private function lessonDurationQuery(): Builder
    {
        return Lesson::query()->with('mediaState:id,lesson_id,duration_seconds');
    }
}
