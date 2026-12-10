<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Course;
use App\Models\CourseSection;
use App\Models\Lesson;
use App\Models\LessonMediaState;
use Illuminate\Database\Query\Builder;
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
        $courseId = (int) $course->getKey();
        $membership = $loadedSections === null
            ? $this->lessonMembership([$courseId])
            : Lesson::query()->whereIntegerInRaw('id', $loadedSections
                ->where('sectionable_type', Lesson::class)->pluck('sectionable_id')->filter()->unique())
                ->selectRaw('? AS course_id, id AS sectionable_id', [$courseId])->toBase();

        return (int) $this->durations($membership)->get($courseId, 0);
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

        $minutes = $this->durations($this->lessonMembership($coursesById->keys()->all()));
        foreach ($coursesById as $courseId => $course) {
            $course->setAttribute('duration_minutes_computed', (int) $minutes->get($courseId, 0));
        }

        return $courses;
    }

    private function lessonMembership(array $courseIds): Builder
    {
        return CourseSection::query()->whereIntegerInRaw('course_id', $courseIds)
            ->where('sectionable_type', Lesson::class)->distinct()->select(['course_id', 'sectionable_id'])->toBase();
    }

    private function durations(Builder $membership): Collection
    {
        $lessons = Lesson::query()
            ->joinSub($membership, 'membership', 'membership.sectionable_id', '=', 'lessons.id')
            ->select('membership.course_id', 'lessons.duration_minutes')
            ->addSelect(['provider_seconds' => LessonMediaState::query()->matchingLessonSource()
                ->whereColumn('lesson_media_states.lesson_id', 'lessons.id')
                ->where('duration_seconds', '>', 0)->select('duration_seconds')->limit(1)]);

        return DB::query()->fromSub($lessons, 'lesson_durations')
            ->groupBy('course_id')->select('course_id')
            ->selectRaw('SUM(COALESCE(provider_seconds,
                CASE WHEN duration_minutes > 0 THEN duration_minutes * 60 ELSE 0 END)) AS seconds')
            ->pluck('seconds', 'course_id')->map(fn ($seconds): int => (int) ceil((int) $seconds / 60));
    }
}
