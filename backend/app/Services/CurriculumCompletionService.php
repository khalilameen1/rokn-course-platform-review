<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Course;
use App\Models\CourseEnrollment;
use App\Models\CourseSection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Owns the irreversible boundary between mutable course authoring and a
 * learner's earned completion.
 */
final class CurriculumCompletionService
{
    public function __construct(
        private readonly CourseSectionSequenceService $sectionSequence,
        private readonly CourseRevisionLearnerReadService $revisionReads,
        private readonly LearningEvidenceService $learningEvidence,
        private readonly CourseAccessPlanService $plans
    ) {}

    public function markCompleted(int $userId, int $courseId): ?int
    {
        return DB::transaction(function () use ($userId, $courseId): ?int {
            // The course is only read here (its published revision); the
            // enrollment row below is the one written, under its own exclusive
            // lock. A shared lock still excludes a concurrent publish and
            // avoids a shared-to-exclusive upgrade deadlock when section
            // completion calls this while holding the course in share mode.
            $course = Course::query()->whereKey($courseId)->sharedLock()->first();
            if (! $course) {
                return null;
            }

            if (! Schema::hasColumns('course_enrollments', [
                'completed_curriculum_revision',
                'curriculum_completed_at',
            ])) {
                return null;
            }

            $enrollment = CourseEnrollment::query()
                ->where('user_id', $userId)
                ->where('course_id', $courseId)
                ->lockForUpdate()
                ->first();
            if (! $enrollment) {
                return null;
            }

            $earnedRevision = (int) ($enrollment->completed_curriculum_revision ?? 0);
            $projectsEnabled = $this->plans->projectsEnabledForEnrollment($enrollment);
            $watchOnlyCompletion = $enrollment->completed_with_projects === false;
            if ($earnedRevision > 0 && ! ($watchOnlyCompletion && $projectsEnabled)) {
                return $earnedRevision;
            }
            if ($course->is_coming_soon) {
                return null;
            }

            // Progress rows capture the learner's completed steps, with
            // project outcomes resolved from their reviews. Check playback
            // evidence before making those steps an immutable course award.
            $sections = $this->sectionSequence->learning(
                CourseSection::query()->where('course_id', $courseId)->get(),
                $projectsEnabled
            );
            if ($sections->isEmpty()) {
                return null;
            }
            $completedSections = $this->revisionReads
                ->completedSectionIds($userId, $sections->pluck('id'))
                ->count();
            if ($completedSections !== $sections->count()) {
                return null;
            }

            $requiredLessons = $sections
                ->filter(fn (CourseSection $section): bool => $section->getSectionType() === 'lesson')
                ->pluck('sectionable_id')->unique();
            if ($this->learningEvidence->verifiedLessonIds($userId, $requiredLessons)->count() !== $requiredLessons->count()) {
                return null;
            }

            $revision = max(1, (int) ($course->last_published_authoring_version ?: $course->authoring_version ?: 1));
            $completion = [
                'completed_curriculum_revision' => $revision,
                'curriculum_completed_at' => now(),
            ];
            if (Schema::hasColumn('course_enrollments', 'completed_with_projects')) {
                $completion['completed_with_projects'] = $projectsEnabled;
            } elseif (! $projectsEnabled) {
                // A rolling deployment may not mistake watching for completing
                // the practical curriculum before its additive scope column exists.
                return null;
            }
            $enrollment->forceFill($completion)->save();

            return $revision;
        }, 3);
    }

    public function earnedRevision(CourseEnrollment $enrollment): ?int
    {
        if (! Schema::hasColumn('course_enrollments', 'completed_curriculum_revision')) {
            return null;
        }

        $revision = (int) ($enrollment->completed_curriculum_revision ?? 0);

        // Completing the watch-only path must not award a practical certificate
        // immediately after an upgrade. The required projects still need passing.
        return $revision > 0 && $enrollment->completed_with_projects !== false ? $revision : null;
    }

    /**
     * Resolve a dashboard page without repeating the same schema probe for
     * every enrollment.
     *
     * @param  Collection<int,CourseEnrollment>  $enrollments
     * @return Collection<int,int> keyed by enrollment id
     */
    public function earnedRevisions(Collection $enrollments): Collection
    {
        if (! Schema::hasColumn('course_enrollments', 'completed_curriculum_revision')) {
            return collect();
        }

        return $enrollments
            ->filter(fn (CourseEnrollment $enrollment): bool => (int) ($enrollment->completed_curriculum_revision ?? 0) > 0
                    && $enrollment->completed_with_projects !== false
            )
            ->mapWithKeys(fn (CourseEnrollment $enrollment): array => [
                (int) $enrollment->id => (int) $enrollment->completed_curriculum_revision,
            ]);
    }
}
