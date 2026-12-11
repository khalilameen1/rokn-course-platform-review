<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\CoachMessageLimits;
use App\Exceptions\AttachmentUploadRejected;
use App\Models\AiInputAttachment;
use App\Models\Course;
use App\Models\User;
use Illuminate\Http\UploadedFile;

final class CourseChatRequestService
{
    public function __construct(
        private CourseAccessPlanService $accessPlans,
        private AiInputAttachmentService $attachments
    ) {}

    /** @return array{state:string, attachment?:AiInputAttachment} */
    public function uploadAttachment(
        User $user,
        Course $course,
        CourseEntitlementService $access,
        UploadedFile $file,
        string $clientUploadId
    ): array {
        if (! $course->isPublishedForLearning()
            || ! $access->hasLearningAccess((int) $user->id, (int) $course->id)
            || ! $access->hasChatAccess((int) $user->id, (int) $course->id)) {
            return ['state' => 'not_found'];
        }

        if ($user->coach_paused) {
            return ['state' => 'student_coach_paused'];
        }

        $enrollment = $access->activeChatEnrollmentFor((int) $user->id, (int) $course->id);
        $terms = $enrollment ? $this->accessPlans->termsForEnrollment($enrollment) : null;
        $contract = $this->attachmentContract($terms);
        if (! $contract['enabled']) {
            return ['state' => 'not_included'];
        }

        try {
            $attachment = $this->attachments->store(
                $user,
                $course,
                $file,
                AiInputAttachment::PURPOSE_COURSE_CHAT,
                $clientUploadId
            );
        } catch (AttachmentUploadRejected $exception) {
            return ['state' => $exception->reason];
        }

        return ['state' => 'uploaded', 'attachment' => $attachment];
    }

    /** @return array{enabled:bool,max_files:int} */
    public function attachmentContract(?array $terms): array
    {
        $payload = $this->accessPlans->publicPayloadFromTerms($terms ?? []);
        $maximum = max(0, (int) ($payload['chat_attachment_max_files'] ?? 0));

        return [
            'enabled' => (bool) ($payload['chat_attachments_enabled'] ?? false) && $maximum > 0,
            'max_files' => min(CoachMessageLimits::attachmentsPerMessage(), $maximum),
        ];
    }
}
