<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\NotificationDeliveryKey;
use App\Data\NotificationAuthoringInput;
use App\Models\Course;
use App\Models\NotificationCampaign;
use App\Models\User;
use App\Support\NotificationAudience;
use App\Support\NotificationCampaignIntent;
use App\Support\NotificationRecipientSelector;
use App\Support\PublicDiskUrl;
use App\Support\RoknAppLink;
use Closure;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final readonly class AdminNotificationCampaignAuthoringService
{
    public function __construct(
        private CoursePublishingService $publishing,
        private StoredFileDeletionService $files,
        private StoredFileUploadService $uploads,
        private NotificationCampaignService $campaigns,
    ) {}

    /** @param Closure(?NotificationCampaign):void $completeIntent */
    public function author(NotificationAuthoringInput $input, Closure $completeIntent): NotificationCampaign
    {
        $targetStudent = $input->targetStudentId !== null
            ? User::query()->students()->findOrFail($input->targetStudentId)
            : null;
        if ($targetStudent && (! (bool) $targetStudent->active || $targetStudent->trashed())) {
            throw ValidationException::withMessages([
                'user_id' => ['فعّل حساب الطالب قبل إرسال الإشعار'],
            ]);
        }

        $titleAr = trim($input->titleAr);
        $messageAr = trim($input->messageAr);
        $titleEn = trim((string) $input->titleEn) ?: $titleAr;
        $messageEn = trim((string) $input->messageEn) ?: $messageAr;
        $courseId = $input->courseId;
        $audience = $targetStudent ? 'all' : $input->audience;
        if (! $targetStudent && ! $courseId && $audience !== 'all') {
            throw ValidationException::withMessages(['course_id' => 'اختر الكورس لهذا الجمهور']);
        }
        $notificationType = self::notificationType($targetStudent !== null, $courseId, $audience, $input->kind);
        $actionLabelAr = trim((string) $input->actionLabel) ?: ($courseId
            ? ($audience === 'enrolled' ? 'أكمل من مكانك' : 'تفاصيل الكورس')
            : 'افتح ركن');
        $link = $courseId
            ? RoknAppLink::course($courseId, ! $targetStudent && $audience === 'enrolled')
            : (RoknAppLink::normalize($input->actionLink) ?: 'rokn://home');
        $scheduledAt = $this->scheduledAt($input->sendAt);
        $authorId = $input->authorId;
        abort_if($authorId <= 0, 403);

        if ($courseId) {
            $this->assertCourseCanReceive($courseId, $audience, $targetStudent !== null);
        }

        $requestId = strtolower($input->requestId);
        $deliveryKey = ($targetStudent
            ? 'admin-message:'.$authorId.':'.$targetStudent->id.':'
            : 'admin-broadcast:'.$authorId.':').$requestId;
        $deliveryKey = NotificationDeliveryKey::normalize($deliveryKey);
        $userIds = $targetStudent ? [(int) $targetStudent->id] : [];
        $imageIdentity = ($targetStudent ? 'notification-user|' : 'notification-campaign|').$deliveryKey;

        $existing = NotificationCampaign::query()->where('delivery_key', $deliveryKey)->first();
        if ($existing) {
            $this->assertReplayMatches(
                $existing,
                $input->image,
                compact(
                    'notificationType', 'audience', 'courseId', 'titleAr', 'titleEn',
                    'messageAr', 'messageEn', 'actionLabelAr', 'link', 'scheduledAt',
                    'userIds', 'imageIdentity'
                )
            );
            $completeIntent($existing);

            return $existing;
        }

        if ($scheduledAt !== null && $scheduledAt->lessThanOrEqualTo(now())) {
            throw ValidationException::withMessages(['send_at' => ['اختر موعد إرسال قادم']]);
        }

        $imagePath = null;
        $imageUrl = null;
        if ($input->image !== null) {
            $image = $input->image;
            $logicalPath = $this->uploads->trackedUploadDestination(
                $image,
                'student-notifications',
                'public',
                $imageIdentity.'|'.hash_file('sha256', $image->getRealPath())
            );
            // Keep the content identity in the filename for replay checks,
            // but never reuse bytes an earlier failed attempt may be deleting.
            $imagePath = dirname($logicalPath).'/'.pathinfo($logicalPath, PATHINFO_FILENAME)
                .'-'.Str::uuid().'.'.pathinfo($logicalPath, PATHINFO_EXTENSION);
            $this->files->trackPotentialOrphan('public', $imagePath);
            $this->uploads->writeTrackedUpload($image, $imagePath, 'public', false);
            $imageUrl = PublicDiskUrl::from($imagePath);
        }

        $campaign = null;
        $committed = false;
        try {
            $intent = new NotificationCampaignIntent(
                notificationType: $notificationType,
                deliveryKey: $deliveryKey,
                audience: new NotificationAudience(
                    selector: $audience,
                    courseId: $courseId,
                    userIds: $userIds
                ),
                titleAr: $titleAr,
                titleEn: $titleEn,
                messageAr: $messageAr,
                messageEn: $messageEn,
                notifiableType: $courseId ? Course::class : null,
                notifiableId: $courseId,
                link: $link,
                imageUrl: $imageUrl,
                actionLabelAr: $actionLabelAr,
                actionLabelEn: $courseId
                    ? ($audience === 'enrolled' ? 'Continue learning' : 'View course')
                    : 'Open Rokn',
                scheduledAt: $scheduledAt,
                authoredBy: $authorId
            );
            DB::transaction(function () use ($completeIntent, $intent, &$campaign): void {
                $queued = $this->campaigns->queue($intent);
                $campaign = NotificationCampaign::query()
                    ->where('delivery_key', $intent->deliveryKey)
                    ->first();
                if (! $queued && ! $campaign) {
                    throw ValidationException::withMessages([
                        'notification_kind' => ['هذا النوع متوقف حاليًا من إعدادات الإشعارات'],
                    ]);
                }
                $completeIntent($campaign);
            }, 3);
            $committed = true;
        } finally {
            if (! $committed && is_string($imagePath) && $imagePath !== '') {
                $this->files->deleteOrQueue('public', $imagePath);
            }
        }

        return $campaign ?? NotificationCampaign::query()
            ->where('delivery_key', $deliveryKey)
            ->firstOrFail();
    }

    /** Send one marked copy through the same writer, never the broadcast selector. */
    public function authorTest(int $authorId, array $validated, string $email): NotificationCampaign
    {
        $student = User::query()->students()->where('email', strtolower(trim($email)))->first();
        if (! $student) {
            throw ValidationException::withMessages(['test_email' => 'لا يوجد حساب طالب بهذا البريد']);
        }
        $validated['user_id'] = (int) $student->id;
        $validated['audience'] = 'all';
        $validated['send_at'] = null;
        $validated['authoring_request_id'] = (string) Str::uuid();
        $validated['title_ar'] = Str::limit('تجربة: '.trim($validated['title_ar']), 80, '');
        if (! empty($validated['title_en'])) {
            $validated['title_en'] = Str::limit('[Test] '.trim($validated['title_en']), 80, '');
        }

        return $this->author(NotificationAuthoringInput::fromValidated($authorId, $validated), static function (): void {});
    }

    /** The stored campaign type; it decides opt-out, quiet hours and cooldown rules. */
    public static function notificationType(bool $individual, ?int $courseId, string $audience, ?string $kind): string
    {
        if ($individual) {
            return 'admin_message';
        }
        if (! $courseId) {
            return $kind === 'service' ? 'service_notice' : 'admin_broadcast';
        }

        return $audience === 'enrolled' ? 'continue_course' : 'course_promotion';
    }

    /**
     * Learners the draft would reach if it were released now, using the same
     * selector delivery uses. Shown and confirmed before a broadcast is queued.
     */
    public function previewRecipientCount(?int $courseId, string $audience, ?string $kind): int
    {
        if ($courseId) {
            $course = Course::query()->find($courseId);
            if (! $course) {
                return 0;
            }
        }

        return NotificationRecipientSelector::students(
            self::notificationType(false, $courseId, $audience, $kind),
            $audience,
            $courseId
        )->count();
    }

    private function scheduledAt(mixed $value): ?Carbon
    {
        if (trim((string) $value) === '') {
            return null;
        }
        $scheduledAt = Carbon::createFromFormat('Y-m-d\TH:i', (string) $value, \App\Support\BusinessClock::timezoneName())->utc();
        if ($scheduledAt->isAfter(now()->addDays(90))) {
            throw ValidationException::withMessages(['send_at' => ['اختر موعدًا خلال ٩٠ يومًا']]);
        }

        return $scheduledAt;
    }

    private function assertCourseCanReceive(int $courseId, string $audience, bool $individual): void
    {
        $course = Course::query()->findOrFail($courseId);
        $audit = $this->publishing->audit($course);
        if ($course->is_coming_soon || ! ($audit['ready'] ?? false)) {
            throw ValidationException::withMessages([
                'course_id' => ['لا يمكن إرسال الطالب إلى كورس غير جاهز للنشر'],
            ]);
        }
        if (! NotificationDeliveryPolicy::allowsHiddenCourse($audience, $individual) && ! $course->is_catalog_visible) {
            throw ValidationException::withMessages([
                'course_id' => ['هذا الكورس مخفي من الكتالوج ولا يصلح لإشعار ترويجي'],
            ]);
        }
    }

    /** @param array<string, mixed> $expected */
    private function assertReplayMatches(
        NotificationCampaign $existing,
        ?UploadedFile $image,
        array $expected
    ): void {
        $scheduledAt = $expected['scheduledAt'];
        // An immediate marketing request can be moved by the delivery policy
        // to the end of quiet hours. That derived time is not authored form
        // data, so a replay of the same intent must not recalculate it later.
        $sameSchedule = true;
        if ($scheduledAt) {
            $effectiveSchedule = NotificationDeliveryPolicy::nextAllowedAt(
                $expected['notificationType'],
                $scheduledAt
            );
            if ($existing->scheduled_at === null && ! $effectiveSchedule->isAfter($existing->created_at->copy()->addSeconds(30))) {
                $effectiveSchedule = null;
            }
            $sameSchedule = $effectiveSchedule === null
                ? $existing->scheduled_at === null
                : $existing->scheduled_at?->equalTo($effectiveSchedule) === true;
        }
        $sameUsers = NotificationAudience::normalizeIds((array) $existing->user_ids)
            === NotificationAudience::normalizeIds($expected['userIds']);
        $samePayload = hash_equals((string) $existing->notification_type, $expected['notificationType'])
            && hash_equals((string) $existing->audience, $expected['audience'])
            && (int) ($existing->course_id ?: 0) === (int) ($expected['courseId'] ?: 0)
            && hash_equals((string) $existing->title_ar, $expected['titleAr'])
            && hash_equals((string) $existing->title_en, $expected['titleEn'])
            && hash_equals((string) $existing->message_ar, $expected['messageAr'])
            && hash_equals((string) $existing->message_en, $expected['messageEn'])
            && hash_equals((string) $existing->action_label_ar, $expected['actionLabelAr'])
            && hash_equals((string) ($existing->link ?: ''), (string) ($expected['link'] ?: ''))
            && $sameSchedule
            && $sameUsers;
        $samePayload = $samePayload
            && ($image === null || $this->notificationImageMatches(
                (string) $existing->image_url,
                $image,
                $expected['imageIdentity']
            ));
        if (! $samePayload) {
            throw ValidationException::withMessages([
                'authoring_request_id' => ["تغيّرت بيانات الإشعار\nأعد فتح النموذج ثم أرسل"],
            ]);
        }
    }

    private function notificationImageMatches(string $url, UploadedFile $image, string $identityPrefix): bool
    {
        $storedIdentity = pathinfo((string) (parse_url($url, PHP_URL_PATH) ?: ''), PATHINFO_FILENAME);
        $parts = explode('-', $storedIdentity, 2);
        if (count($parts) === 2 && Str::isUuid($parts[1])) {
            $storedIdentity = $parts[0];
        }

        return $storedIdentity !== '' && hash_equals(
            $storedIdentity,
            hash('sha256', $identityPrefix.'|'.hash_file('sha256', $image->getRealPath()))
        );
    }
}
