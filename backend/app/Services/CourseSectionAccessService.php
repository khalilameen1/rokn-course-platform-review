<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Course;
use App\Models\CourseEnrollment;
use App\Models\CourseSection;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Collection;

/** Read-only subscription and crossing-project gates shared by every learner surface. */
final readonly class CourseSectionAccessService
{
    public function __construct(
        private CourseModuleAccessService $courseAccess,
        private CourseSectionSequenceService $sectionSequence,
        private CourseRevisionLearnerReadService $revisionReads,
        private CourseAccessPlanService $plans
    ) {}

    public function canAccessSection(User $user, CourseSection $section): bool
    {
        return (bool) $this->sectionAccessState($user, $section)['can_access'];
    }

    /** @return array{can_access:bool,is_locked:bool,lock_reason:?string} */
    public function sectionAccessState(User $user, CourseSection $section): array
    {
        $course = $section->relationLoaded('course')
            ? $section->course
            : Course::find($section->course_id);
        if (! $course || ! $this->courseAccess->hasCourseAccess($user, $course)) {
            return [
                'can_access' => false,
                'is_locked' => true,
                'lock_reason' => 'course_purchase_required',
            ];
        }
        if ($section->getSectionType() === 'project' && ! $this->projectsEnabledForUser((int) $user->id, (int) $course->id)) {
            return ['can_access' => false, 'is_locked' => true, 'lock_reason' => 'projects_not_included'];
        }

        return $this->sequenceState($user, $section);
    }

    /**
     * Sequence gate only. Mutation callers must authorize the course/plan first
     * and retain their transaction locks through the eventual progress write.
     *
     * @return array{can_access:bool,is_locked:bool,lock_reason:?string}
     */
    public function sequenceState(User $user, CourseSection $section): array
    {
        $projectsEnabled = $this->projectsEnabledForUser((int) $user->id, (int) $section->course_id);
        // Only crossing projects can lock another step. Keep ordering and review
        // resolution in their existing owners, including across curriculum revisions.
        $candidates = CourseSection::query()
            ->where('course_id', $section->course_id)
            ->where(function ($query) use ($section, $projectsEnabled): void {
                $query->whereKey($section->id);
                if ($projectsEnabled) {
                    $query->orWhere('sectionable_type', Project::class);
                }
            })->get(['id', 'module_id', 'order', 'sectionable_type', 'sectionable_id']);
        $ordered = $this->sectionSequence->learning($candidates, $projectsEnabled);
        $position = $ordered->search(fn (CourseSection $step): bool => $step->is($section));
        if ($position === false) {
            return ['can_access' => false, 'is_locked' => true, 'lock_reason' => null];
        }

        // Only projects before the requested section can deny entrance to it.
        $gate = $this->crossingProjectGate($ordered->take($position), (int) $user->id);

        return $this->crossingProjectAccess($position, $gate['blocking_position']);
    }

    public function sectionLockStatus(
        Collection $sections,
        Collection $completedSectionIds,
        ?int $userId = null,
        ?bool $projectsEnabled = null
    ): Collection {
        $projectsEnabled ??= $this->projectsEnabledForUser($userId, (int) $sections->first()?->course_id);
        $orderedSections = $this->sectionSequence->learning($sections, $projectsEnabled);
        $gate = $this->crossingProjectGate($orderedSections, $userId);

        return $orderedSections->map(function (CourseSection $section, int $position) use ($completedSectionIds, $gate, $userId): array {
            $isProject = $section->getSectionType() === 'project';
            // Review status is authoritative for a project. The derived
            // progress row can lag a committed review and must never open or
            // close a crossing gate by itself.
            $isCompleted = $isProject && $userId
                ? $gate['passed_projects']->contains($section->sectionable_id)
                : $completedSectionIds->contains($section->id);

            return [
                'section_id' => $section->id,
                'title' => $section->title_ar ?? $section->title,
                'type' => $section->getSectionType(),
                'order' => $section->order,
                'module_id' => $section->module_id,
                'is_completed' => $isCompleted,
                ...$this->crossingProjectAccess($position, $gate['blocking_position']),
            ];
        });
    }

    /** @return array{blocking_position:int|null,passed_projects:Collection} */
    private function crossingProjectGate(Collection $orderedSections, ?int $userId): array
    {
        $projects = $orderedSections->filter(fn (CourseSection $section): bool => $section->getSectionType() === 'project');
        $projectIds = $projects->pluck('sectionable_id')->filter();
        $passed = $userId && $projectIds->isNotEmpty()
            ? $this->revisionReads->passedProjectIds($userId, $projectIds)
            : collect();
        $blockingPosition = $userId
            ? $projects->search(fn (CourseSection $section): bool => ! $passed->contains($section->sectionable_id))
            : false;

        return [
            'blocking_position' => $blockingPosition === false ? null : (int) $blockingPosition,
            'passed_projects' => $passed,
        ];
    }

    /** @return array{can_access:bool,is_locked:bool,lock_reason:?string} */
    private function crossingProjectAccess(int $position, ?int $blockingPosition): array
    {
        $blocked = $blockingPosition !== null && $position > $blockingPosition;

        return [
            'can_access' => ! $blocked,
            'is_locked' => $blocked,
            'lock_reason' => $blocked ? 'module_project_not_passed' : null,
        ];
    }

    public function projectsEnabledForUser(?int $userId, int $courseId): bool
    {
        if (! $userId || ! $courseId) {
            return true;
        }

        $enrollment = CourseEnrollment::query()
            ->where('user_id', $userId)->where('course_id', $courseId)->first();

        // Public/legacy callers retain the full curriculum. Access itself is
        // enforced separately; only an explicit captured watch-only plan skips projects.
        return ! $enrollment || $this->plans->projectsEnabledForEnrollment($enrollment);
    }
}
