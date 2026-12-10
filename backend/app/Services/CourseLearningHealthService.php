<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Course;
use App\Models\CourseEnrollment;
use App\Models\StudentSectionProgress;
use App\Support\SectionProgressSummary;

final class CourseLearningHealthService
{
    public function __construct(
        private readonly CourseSectionSequenceService $sectionSequence,
        private readonly CourseRevisionLearnerReadService $revisionReads,
        private readonly CourseAccessPlanService $plans
    ) {}

    /**
     * Real learner progress for one course, aggregated without exposing student
     * identities to the course-authoring role.
     *
     * @return array{
     *   enrolled_students:int,
     *   started_students:int,
     *   completed_students:int,
     *   not_started_students:int,
     *   average_progress_percentage:int
     * }
     */
    public function forCourse(Course $course): array
    {
        $sections = $this->sectionSequence
            ->learning($course->sections()->get([
                'id', 'course_id', 'module_id', 'section_type',
                'sectionable_type', 'order',
            ]));
        $sectionIds = $sections->pluck('id')->flip();
        $watchOnlyIds = $this->sectionSequence->forProjectsPolicy($sections, false)->pluck('id')->flip();
        $enrollments = CourseEnrollment::query()
            ->where('course_id', $course->id)
            ->active()
            ->whereHas('user', fn ($users) => $users->whereNull('deleted_at')->whereRaw('LOWER(role) = ?', ['client']))
            ->with('order:id,payment_method')
            ->get(['id', 'user_id', 'order_id', 'access_plan_id', 'access_plan_snapshot']);
        $completedByStudent = $this->revisionReads
            ->sectionProgressRowsForUsers($enrollments->pluck('user_id'), $sectionIds->keys())
            ->where('is_completed', true)
            ->groupBy('user_id');

        $started = 0;
        $completed = 0;
        $sumProgress = 0.0;
        foreach ($enrollments as $enrollment) {
            $entitledIds = $this->plans->projectsEnabledForEnrollment($enrollment) ? $sectionIds : $watchOnlyIds;
            $total = $entitledIds->count();
            if ($total === 0) {
                continue;
            }

            $count = $completedByStudent->get((int) $enrollment->user_id, collect())
                ->filter(fn (StudentSectionProgress $progress): bool => $entitledIds->has((int) $progress->course_section_id))
                ->count();
            $started += (int) ($count > 0);
            $completed += (int) SectionProgressSummary::isComplete($count, $total);
            $sumProgress += $count / $total;
        }

        $enrolled = $enrollments->count();

        return [
            'enrolled_students' => $enrolled,
            'started_students' => $started,
            'completed_students' => $completed,
            'not_started_students' => $enrolled - $started,
            'average_progress_percentage' => $enrolled > 0
                ? (int) round(($sumProgress / $enrolled) * 100)
                : 0,
        ];
    }
}
