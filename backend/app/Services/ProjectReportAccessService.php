<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Course;
use App\Models\CourseEnrollment;
use App\Models\ProjectSubmission;
use App\Models\User;
use App\Support\ProjectSubmissionEvaluationSnapshot;

final readonly class ProjectReportAccessService
{
    public function __construct(
        private CourseEntitlementService $access,
        private CourseAccessPlanService $plans,
    ) {}

    /**
     * @return array{reason: string}|array{
     *     reason: null,
     *     snapshot: array<string, mixed>,
     *     course: Course,
     *     enrollment: CourseEnrollment,
     *     terms: array<string, mixed>,
     *     contract: array<string, mixed>
     * }
     */
    public function resolve(ProjectSubmission $submission): array
    {
        if (! User::query()->whereKey($submission->user_id)->where('active', true)->exists()) {
            return ['reason' => 'account_unavailable'];
        }
        $snapshot = ProjectSubmissionEvaluationSnapshot::fromSubmission($submission);
        $courseId = (int) data_get($snapshot, 'course_id', 0);
        $course = $courseId > 0 ? Course::query()->find($courseId) : null;
        if (! $snapshot || ! $course) {
            return ['reason' => 'project_context_missing'];
        }
        $enrollment = $this->access->activeCapturedEnrollmentFor(
            (int) $submission->user_id,
            $courseId,
            (int) data_get($snapshot, 'access.enrollment_id'),
        );
        $currentTerms = $enrollment ? $this->plans->termsForEnrollment($enrollment) : null;
        $terms = data_get($snapshot, 'access.terms');
        $terms = is_array($terms) ? $terms : null;
        $contract = $this->plans->publicPayloadFromTerms($terms ?? []);
        // The submitted scope stays frozen; the current entitlement must still fund its report.
        if (! $enrollment || ! $currentTerms || ! $terms
            || ! $this->access->enrollmentAllowsVariableCostFeatures($enrollment)
            || ! (bool) $this->plans->publicPayloadFromTerms($currentTerms)['project_report_enabled']
            || ! (bool) $contract['project_report_enabled']) {
            return ['reason' => 'report_not_included'];
        }

        return [
            'reason' => null,
            'snapshot' => $snapshot,
            'course' => $course,
            'enrollment' => $enrollment,
            'terms' => $terms,
            'contract' => $contract,
        ];
    }
}
