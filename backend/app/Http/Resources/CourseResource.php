<?php

namespace App\Http\Resources;

use App\Support\ProjectSubmissionText;
use App\Support\CoachMessageLimits;
use App\Models\CourseEnrollment;
use App\Models\CourseSection;
use App\Models\Lesson;
use App\Models\Project;
use App\Models\User;
use App\Services\CourseAccessPlanService;
use App\Services\CourseAttachmentService;
use App\Services\CourseRatingEligibilityService;
use App\Services\CourseRevisionLearnerReadService;
use App\Services\CourseSectionAccessService;
use App\Services\CourseSectionSequenceService;
use App\Services\LessonMediaDeliveryService;
use App\Services\ProjectSubmissionFilePolicy;
use App\Services\ProjectSubmissionPresenter;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class CourseResource extends BaseCourseResource
{
    private ?LessonMediaDeliveryService $lessonDelivery = null;

    private array $fullSectionContentCache = [];

    private array $sectionLockCache = [];

    private Collection $sectionAccessStates;

    private Collection $projectSubmissions;

    private string $projectFeedbackLevel = 'pass_only';

    private array $projectFeedbackContract = [
        'project_report_enabled' => false,
        'project_thread_reply_enabled' => false,
        'project_message_limit' => 0,
        'project_token_budget' => 0,
    ];

    private bool $projectReplyRiskAllowed = false;

    private Collection $resolvedCompletedSectionIds;

    private array $resolvedEntitlement;

    private ?CourseEnrollment $resolvedEnrollment;

    private User $resourceUser;

    private ?User $dashboardPreviewUser = null;

    private bool $projectsEnabled = true;

    /** Reuse the access/progress work already performed by the details query. */
    public function withLearningContext(
        User $user,
        Collection $completedSectionIds,
        array $entitlement,
        ?CourseEnrollment $enrollment
    ): static {
        $this->resourceUser = $user;
        $this->resolvedCompletedSectionIds = $completedSectionIds;
        $this->resolvedEntitlement = $entitlement;
        $this->resolvedEnrollment = $enrollment;

        return $this;
    }

    /**
     * Render the learner contract for an authenticated dashboard preview.
     *
     * This context exists only for this resource instance. It deliberately
     * starts with no learner progress and never creates an enrollment or
     * changes the course publication state.
     *
     * @param  array<string, mixed>  $planContract
     */
    public function withDashboardPreviewContext(User $actor, array $planContract): static
    {
        $this->dashboardPreviewUser = $actor;
        $this->projectFeedbackContract = $planContract;
        $this->projectReplyRiskAllowed = (bool) (
            $planContract['project_thread_reply_enabled'] ?? false
        );
        $this->projectFeedbackLevel = (string) (
            $planContract['project_feedback_level'] ?? 'pass_only'
        );

        return $this;
    }

    /**
     * Full course resource with sensitive data and section lock status for authorized users
     *
     * @param  Request  $request
     * @return array
     */
    public function toArray($request)
    {
        $baseData = $this->courseData($request, includePublicModules: false);
        $baseData['certificate_upgrade_available'] = (bool) ($this->resolvedEntitlement['certificate_upgrade_available'] ?? false);

        $user = $this->dashboardPreviewUser ?? $this->resourceUser;
        // A dashboard actor supplies identity only so the entitled resource
        // follows the same branch as the app. Their own progress, attempts and
        // submissions must never leak into a fresh-student preview.
        $learnerStateUser = $this->dashboardPreviewUser ? null : $user;
        $this->projectsEnabled = (bool) ($this->resolvedEntitlement['projects_available'] ?? true);
        $sections = $this->relationLoaded('modules')
            ? app(CourseSectionSequenceService::class)
                ->fromModules($this->modules)
            : collect();
        $completedSectionIds = $this->resolvedCompletedSectionIds;
        $projectIds = $sections
            ->filter(fn ($section) => $section->getSectionType() === 'project')
            ->pluck('sectionable_id')
            ->filter()
            ->unique()
            ->values();
        $revisionReads = app(CourseRevisionLearnerReadService::class);
        $this->projectSubmissions = ($learnerStateUser && $projectIds->isNotEmpty())
            ? $revisionReads->projectSubmissions(
                (int) $learnerStateUser->id,
                $projectIds,
                ['aiInputAttachments', 'feedbackThread.enrollment']
            )
            : collect();
        $this->sectionAccessStates = app(CourseSectionAccessService::class)
            ->sectionLockStatus(
                $sections,
                $completedSectionIds,
                $learnerStateUser ? (int) $learnerStateUser->id : null,
                $this->projectsEnabled
            )
            ->keyBy('section_id');

        // Check if user is enrolled in this course
        $enrollment = $this->resolvedEnrollment;
        // Only an authoritative captured entitlement change retires a local
        // exhausted-chat gate. Catalogue edits must not renew purchased rights.
        $baseData['chat_entitlement_revision'] = $learnerStateUser && $enrollment
            ? hash('sha256', json_encode([
                $enrollment->id,
                $enrollment->access_plan_order_id,
                app(CourseAccessPlanService::class)->termsForEnrollment($enrollment),
            ], JSON_THROW_ON_ERROR)) : null;
        if ($user) {
            $this->projectFeedbackLevel = (string) (
                $this->resolvedEntitlement['project_feedback_level']
                ?? 'pass_only'
            );
            if ($enrollment) {
                $plans = app(CourseAccessPlanService::class);
                $terms = $plans->termsForEnrollment($enrollment);
                if ($terms) {
                    $this->projectFeedbackContract = $plans->publicPayloadFromTerms($terms);
                    $variableCostAllowed = (bool) (
                        $this->resolvedEntitlement['chat_available'] ?? false
                    ) || $this->projectFeedbackLevel !== 'pass_only';
                    $this->projectReplyRiskAllowed = (bool) (
                        $this->projectFeedbackContract['project_thread_reply_enabled'] ?? false
                    ) && $variableCostAllowed;
                    $this->projectFeedbackLevel = $variableCostAllowed
                        ? (string) ($this->projectFeedbackContract['project_feedback_level'] ?? 'pass_only')
                        : 'pass_only';
                }
            }
            if ($this->dashboardPreviewUser) {
                $this->projectFeedbackLevel = (string) (
                    $this->projectFeedbackContract['project_feedback_level'] ?? 'pass_only'
                );
                $this->projectReplyRiskAllowed = (bool) (
                    $this->projectFeedbackContract['project_thread_reply_enabled'] ?? false
                );
            }
        }

        $attachments = app(CourseAttachmentService::class);
        $hasCourseAccess = $user
            ? (bool) ($this->resolvedEntitlement['has_learning_access'] ?? false)
            : false;

        $promptFrequency = (string) ($this->attachment_prompt_frequency
            ?: config('course_attachments.prompt.default_frequency', 'once_per_course'));
        if (! array_key_exists(
            $promptFrequency,
            (array) config('course_attachments.prompt.frequencies', [])
        )) {
            $promptFrequency = 'once_per_course';
        }
        $activePdfs = $this->relationLoaded('activePdfs') ? $this->activePdfs : collect();
        $hasDownloadableAttachments = $activePdfs->isNotEmpty();
        $baseData['attachments_count'] = $activePdfs->count();
        if ($hasCourseAccess && $user && $hasDownloadableAttachments) {
            $baseData['attachments'] = $activePdfs
                ->map(fn ($pdf) => $attachments->pdfPayload(
                    $user,
                    $this->resource,
                    $pdf
                ))
                ->values();
        }
        $baseData['attachment_prompt'] = [
            'enabled' => $hasCourseAccess
                && $hasDownloadableAttachments
                && (bool) $this->attachment_prompt_enabled,
            'at_seconds' => max(0, (int) (
                $this->attachment_prompt_at_seconds
                ?? config('course_attachments.prompt.at_seconds', 20)
            )),
            'title' => trim((string) $this->attachment_prompt_title)
                ?: (string) config('learner_contracts.attachment_prompt_copy.title'),
            'body' => trim((string) $this->attachment_prompt_body)
                ?: (string) config('learner_contracts.attachment_prompt_copy.body'),
            'button_text' => trim((string) $this->attachment_prompt_button_text)
                ?: (string) config('learner_contracts.attachment_prompt_copy.button_text'),
            'frequency' => $promptFrequency,
        ];

        // Add enrollment information
        $baseData['enrollment'] = $enrollment ? [
            'id' => $enrollment->id,
            'enrolled_at' => $enrollment->enrolled_at,
            'expires_at' => $enrollment->expires_at,
            'is_active' => $enrollment->isActive(),
            'access_granted_at' => $enrollment->access_granted_at,
        ] : null;

        $baseData += app(CourseRatingEligibilityService::class)->viewerState($learnerStateUser, $this->resource, $hasCourseAccess);
        $planAttachmentMax = max(0, (int) ($this->projectFeedbackContract['chat_attachment_max_files'] ?? 0));
        $baseData['chat_attachments_enabled'] = $hasCourseAccess
            && (bool) ($this->projectFeedbackContract['chat_attachments_enabled'] ?? false)
            && $planAttachmentMax > 0;
        $baseData['chat_attachment_max_bytes'] = ProjectSubmissionFilePolicy::maximumFileKilobytes() * 1024;
        $baseData['chat_attachment_max_files'] = $baseData['chat_attachments_enabled']
            ? min(CoachMessageLimits::attachmentsPerMessage(), $planAttachmentMax)
            : 0;
        $baseData['projects_available'] = $hasCourseAccess && $this->projectsEnabled;

        $sequence = app(CourseSectionSequenceService::class);
        // Public project briefs stay out of the playable learning sequence (including on older clients).
        if (! $this->projectsEnabled && $this->resource->relationLoaded('modules')) {
            $baseData['project_briefs'] = $sequence->orderedSiblings($this->resource->getRelation('modules'))
                ->flatMap(fn ($module) => $sequence->orderedSiblings($module->sections)
                    ->filter(fn ($section): bool => $section->getSectionType() === 'project')
                    ->map(fn ($section): array => [
                        'id' => $section->id,
                        'title' => $section->title,
                        'order' => $section->order,
                        'requirements' => $section->sectionable?->requirements_text,
                        'module_id' => $module->id,
                        'module_title' => $module->outlineTitle(),
                        'module_order' => $module->order,
                    ]))
                ->values();
        }

        // Override modules with full content and lock status for sections
        $baseData['modules'] = $this->whenLoaded('modules', function () use ($sequence) {
            return $sequence->orderedSiblings($this->resource->getRelation('modules'))->map(function ($module) use ($sequence) {
                $moduleSections = $sequence->forProjectsPolicy(
                    $sequence->orderedSiblings($module->sections ?? collect()),
                    $this->projectsEnabled
                );
                $sections = $moduleSections->map(
                    fn ($section): array => $this->learnerSectionPayload($section)
                );

                $moduleData = [
                    'id' => $module->id,
                    'title' => $module->outlineTitle(),
                    'order' => $module->order,
                    'is_locked' => ! $sections->contains(
                        fn (array $section): bool => ! $section['is_locked'] || $section['is_preview']
                    ),
                    'sections' => $sections,
                ];

                return $moduleData;
            })->filter(fn (array $module): bool => $module['sections']->isNotEmpty())->values();
        });

        return $baseData;
    }

    /** Build the entitled section contract used by the canonical module graph. */
    private function learnerSectionPayload($section): array
    {
        $isLocked = $this->isSectionLockedFromState($section);
        $isPreview = $section->getSectionType() === 'lesson'
            && ($section->sectionable?->isPlayablePreview() ?? false);
        $mediaUnavailable = $section->getSectionType() === 'lesson'
            && ! ($section->sectionable?->hasReadyMediaState() ?? false);
        $accessReason = $this->sectionAccessStates->get((int) $section->id)['lock_reason'] ?? null;
        $isLocked = $isLocked || $mediaUnavailable;
        $data = $this->sectionIdentity($section) + [
            'is_preview' => $isPreview,
            'is_locked' => $isLocked,
            'is_completed' => (bool) (
                $this->sectionAccessStates->get((int) $section->id)['is_completed'] ?? false
            ),
            'lock_reason' => $accessReason ?: ($mediaUnavailable ? 'media_not_ready' : null),
        ];

        if ($isLocked && $section->getSectionType() === 'project') {
            $data['project_brief'] = $section->sectionable?->requirements_text;
        }

        // Never serialize playable URLs, private project content or
        // external links for a gated step. Explicit previews remain playable.
        if (! $isLocked || $isPreview) {
            $data['content'] = $this->getFullSectionContent($section);
        }

        return $data;
    }

    protected function isSectionLockedFromState($section): bool
    {
        $sectionId = (int) $section->id;
        if (array_key_exists($sectionId, $this->sectionLockCache)) {
            return $this->sectionLockCache[$sectionId];
        }

        return $this->sectionLockCache[$sectionId] = (bool) (
            $this->sectionAccessStates->get($sectionId)['is_locked'] ?? true
        );
    }

    protected function getFullSectionContent(CourseSection $section): ?array
    {
        $sectionId = (int) $section->id;
        if (array_key_exists($sectionId, $this->fullSectionContentCache)) {
            return $this->fullSectionContentCache[$sectionId];
        }

        $content = $this->sectionSummaryContent($section);
        if ($content === null) {
            return null;
        }

        // Add type-specific full data (including sensitive data)
        $item = $section->sectionable;
        switch ($section->getSectionType()) {
            case 'lesson':
                if (! $item instanceof Lesson) {
                    return null;
                }
                // Paid media is issued only by the per-user playback manifest
                // endpoint. Keeping it out of the broad course payload limits
                // link reuse and makes session telemetry authoritative.
                $videoData = $content['is_opened']
                    ? ($this->lessonDelivery ??= app(LessonMediaDeliveryService::class))->forLesson($item)
                    : [
                        'video_source_type' => 'bunny',
                        'video_link' => null,
                        'bunny_video_url' => null,
                        'bunny_video_expires_at' => null,
                    ];
                $content['video_source_type'] = $videoData['video_source_type'];
                $content['video_link'] = $videoData['video_link'];
                $content['bunny_video_url'] = $videoData['bunny_video_url'];
                $content['bunny_video_expires_at'] = $videoData['bunny_video_expires_at'];
                break;

            case 'project':
                if (! $item instanceof Project) {
                    return null;
                }
                $projectSubmissionMimeTypes = app(
                    ProjectSubmissionFilePolicy::class
                )->allowedMimeTypes($item);
                $content['requirements_text'] = $item->requirements_text ?? null;
                $content['is_graduation_project'] = $item->is_graduation_project ?? false;
                $content['submission_text_enabled'] = (bool) $item->submission_text_enabled;
                $content['submission_files_enabled'] = $projectSubmissionMimeTypes !== [];
                $content['submission_max_files'] = ProjectSubmissionFilePolicy::maximumFiles($item);
                $content['submission_minimum_text_graphemes'] = ProjectSubmissionText::minimumGraphemes();
                $content['submission_max_file_bytes'] = ProjectSubmissionFilePolicy::maximumFileBytes();
                $content['submission_allowed_mime_types'] = $projectSubmissionMimeTypes;
                $submission = $this->projectSubmissions->get((int) $item->id);
                // A report tied to the resolved enrollment shares its financial entitlement.
                $usesResolvedEnrollment = $this->resolvedEnrollment !== null
                    && (int) $submission?->feedbackThread?->enrollment_id === (int) $this->resolvedEnrollment->id;
                $content['latest_submission'] = $submission
                    ? app(ProjectSubmissionPresenter::class)->present(
                        $submission,
                        includeThreadTranscript: false,
                        resolvedReplyEligibility: $usesResolvedEnrollment ? $this->projectReplyRiskAllowed : null
                    )
                    : null;
                $content['project_feedback'] = [
                    'level' => $this->projectFeedbackLevel,
                    'output_enabled' => (bool) (
                        $this->projectFeedbackContract['project_output_enabled'] ?? false
                    ),
                    'report_enabled' => (bool) (
                        $this->projectFeedbackContract['project_report_enabled'] ?? false
                    ) && $this->projectFeedbackLevel !== 'pass_only',
                    'reply_enabled' => (bool) (
                        $this->projectFeedbackContract['project_thread_reply_enabled'] ?? false
                    ) && $this->projectReplyRiskAllowed,
                    'message_limit' => max(0, (int) (
                        $this->projectFeedbackContract['project_message_limit'] ?? 0
                    )),
                    'token_budget' => max(0, (int) (
                        $this->projectFeedbackContract['project_token_budget'] ?? 0
                    )),
                ];
                break;

        }

        return $this->fullSectionContentCache[$sectionId] = $content;
    }
}
