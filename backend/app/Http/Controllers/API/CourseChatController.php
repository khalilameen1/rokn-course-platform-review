<?php

declare(strict_types=1);

namespace App\Http\Controllers\API;

use App\Support\CoachMessageLimits;
use App\Exceptions\AiChatDailyLimitReachedException;
use App\Exceptions\StudentCoachPausedException;
use App\Http\Controllers\Controller;
use App\Models\AiInputAttachment;
use App\Models\Course;
use App\Models\CourseChatTurn;
use App\Services\AiConsentService;
use App\Services\AiFailurePolicy;
use App\Services\AiInputAttachmentService;
use App\Services\AiPromptPolicy;
use App\Services\ApiResponseService;
use App\Services\CourseAccessPlanService;
use App\Services\CourseChatAdmissionService;
use App\Services\CourseChatDispatchResult;
use App\Services\CourseChatPromptContextService;
use App\Services\CourseChatReplyDispatcher;
use App\Services\CourseChatRequestService;
use App\Services\CourseChatTurnService;
use App\Services\ProjectSubmissionFilePolicy;
use App\Services\CourseEntitlementService;
use App\Services\ProjectAttachmentDownloadService;
use App\Support\RoknLocale;
use App\Support\UnicodeText;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

final class CourseChatController extends Controller
{
    private const LESSON_LOCKED_MESSAGE = 'المقطع غير متاح دلوقتي';

    public function __construct(
        private readonly CourseAccessPlanService $accessPlans,
        private readonly CourseChatReplyDispatcher $dispatcher,
        private readonly CourseChatTurnService $turns,
        private readonly AiInputAttachmentService $attachments,
        private readonly CourseChatRequestService $requests,
        private readonly CourseChatAdmissionService $admission,
        private readonly CourseChatPromptContextService $promptContext,
        private readonly AiFailurePolicy $failurePolicy,
        private readonly ApiResponseService $responses
    ) {}

    public function uploadAttachment(Request $request, Course $course, CourseEntitlementService $access): JsonResponse
    {
        $validated = $request->validate([
            'client_upload_id' => 'required|uuid',
            'attachment' => [
                'required', 'file',
                'max:'.ProjectSubmissionFilePolicy::maximumFileKilobytes(),
                'mimetypes:'.implode(',', $this->attachments->requestMimeTypes()),
            ],
        ]);
        $result = $this->requests->uploadAttachment(
            auth('api')->user(),
            $course,
            $access,
            $validated['attachment'],
            (string) $validated['client_upload_id']
        );
        if ($result['state'] === 'not_found') {
            abort(404);
        }
        if ($result['state'] === 'student_coach_paused') {
            return $this->responses->error('الشات متوقف حاليًا على حسابك', 403, null, ['code' => 'student_coach_paused']);
        }
        if ($result['state'] === 'not_included') {
            return $this->responses->error('المرفقات غير متاحة في فئتك الحالية', 403, null, ['code' => 'chat_attachments_not_included']);
        }
        if ($result['state'] === 'unsupported') {
            return $this->responses->error('صيغة الملف غير مدعومة', 422, null, ['code' => 'attachment_type_unsupported']);
        }
        if ($result['state'] === 'limit_reached') {
            return $this->responses->error('لديك ملفات مرفوعة لم ترسلها بعد أرسلها أولًا ثم حاول مرة أخرى', 422, null, ['code' => 'attachment_staging_limit_reached']);
        }
        if ($result['state'] === 'identity_conflict') {
            return $this->responses->error('تعذر استكمال رفع هذا الملف', 409, null, ['code' => 'attachment_identity_conflict']);
        }
        $attachment = $result['attachment'];

        return $this->responses->success([
            'id' => (string) $attachment->public_id,
            'name' => (string) $attachment->original_file_name,
            'mime_type' => (string) $attachment->mime_type,
            'size_bytes' => (int) $attachment->size_bytes,
        ], 'تم رفع الملف');
    }

    public function history(Request $request, CourseEntitlementService $access): JsonResponse
    {
        $validated = $request->validate([
            'course_id' => 'required|integer|exists:courses,id',
            'lesson_id' => 'nullable|integer|exists:lessons,id',
            'per_page' => 'nullable|integer|min:1|max:50',
            'cursor' => 'nullable|string|max:500',
        ]);
        $user = auth('api')->user();
        $course = Course::query()->findOrFail((int) $validated['course_id']);
        if (! $course->isPublishedForLearning() || ! $access->hasLearningAccess($user->id, $course->id)) {
            return $this->responses->error('المحادثة غير متاحة', 404);
        }

        $lessonId = null;
        if (isset($validated['lesson_id'])) {
            $lesson = $this->promptContext->currentLesson((int) $validated['lesson_id'], $course);
            if (! $lesson) {
                return $this->responses->error('المقطع لا ينتمي إلى هذا الكورس', 422);
            }
            $lessonId = (int) $lesson->id;
        }

        $page = $this->turns->page(
            (int) $user->id,
            (int) $course->id,
            $lessonId,
            (int) ($validated['per_page'] ?? 20)
        );
        $turnIds = collect($page->items())->pluck('id')->all();
        $attachmentsByTurn = AiInputAttachment::query()
            ->where('owner_type', AiInputAttachment::OWNER_COURSE_CHAT_TURN)
            ->whereIn('owner_id', $turnIds)
            ->where('user_id', $user->id)
            ->where('course_id', $course->id)
            ->where('status', AiInputAttachment::READY)
            ->orderBy('id')
            ->get(['owner_id', 'user_id', 'public_id', 'original_file_name', 'mime_type', 'size_bytes'])
            ->groupBy('owner_id');
        $messages = collect($page->items())
            ->reverse()
            ->flatMap(function (CourseChatTurn $turn) use ($attachmentsByTurn): array {
                $failure = $turn->status === CourseChatTurn::FAILED
                    ? $this->failurePolicy->describe((string) $turn->error_code)
                    : null;
                $failedAnswer = $turn->status === CourseChatTurn::FAILED
                    ? $this->failedAnswerText($turn)
                    : null;
                $assistantText = in_array($turn->status, [
                    CourseChatTurn::STREAMING,
                    CourseChatTurn::COMPLETED,
                ], true)
                    ? trim((string) $turn->answer)
                    : $failedAnswer;
                $turnAttachments = $attachmentsByTurn->get($turn->id, collect())
                    ->map(fn (AiInputAttachment $attachment): array => ProjectAttachmentDownloadService::studentMetadata($attachment))
                    ->values()->all();

                return [[
                    'id' => 'user-'.$turn->public_id,
                    'role' => 'user',
                    'text' => (string) $turn->question,
                    'client_request_id' => (string) $turn->client_request_id,
                    'delivery_status' => in_array($turn->status, [
                        CourseChatTurn::QUEUED,
                        CourseChatTurn::STREAMING,
                    ], true) ? 'sent' : $turn->status,
                    'created_at' => $turn->created_at?->toIso8601String(),
                    'context_eligible' => $turn->status === CourseChatTurn::COMPLETED,
                    'attachments' => $turnAttachments,
                ], [
                    'id' => 'assistant-'.$turn->public_id,
                    'role' => 'assistant',
                    'text' => $assistantText,
                    'client_request_id' => (string) $turn->client_request_id,
                    'delivery_status' => (string) $turn->status,
                    'error_code' => $turn->status === CourseChatTurn::FAILED
                        ? ((string) $turn->error_code ?: 'chat_turn_failed')
                        : null,
                    'failure_category' => $failure['category'] ?? null,
                    'can_retry' => $failure['can_retry'] ?? null,
                    'retry_after_seconds' => $failure['retry_after_seconds'] ?? null,
                    'partial' => $failedAnswer !== null,
                    'created_at' => ($turn->completed_at ?? $turn->updated_at)?->toIso8601String(),
                    'context_eligible' => $turn->status === CourseChatTurn::COMPLETED,
                ]];
            })
            ->values();

        return $this->responses->success([
            'coach_paused' => (bool) $user->coach_paused,
            'messages' => $messages,
            'next_cursor' => $page->nextCursor()?->encode(),
        ], 'تم تحميل المحادثة');
    }

    /**
     * Lightweight polling path for a turn already admitted to the AI queue.
     * A pure read (RFC 9110 safe method): stuck turns are recovered by the
     * scheduled ai:recover-chat-turns command, not by the poll.
     */
    public function events(string $clientRequestId): \Symfony\Component\HttpFoundation\Response
    {
        $snapshot = $this->status($clientRequestId);
        if (! $snapshot->isSuccessful()) {
            return $snapshot;
        }

        $response = response()->eventStream(function () use ($snapshot, $clientRequestId): \Generator {
            $deadline = microtime(true) + 6;
            $previous = null;
            do {
                $body = $snapshot->getData(true);
                if ($body !== $previous) {
                    yield $body;
                    $previous = $body;
                }
                if (! in_array($body['data']['turn_status'] ?? null, ['queued', 'streaming'], true)
                    || microtime(true) >= $deadline || connection_aborted()) {
                    break;
                }
                usleep(750000);
                $snapshot = $this->status($clientRequestId);
            } while ($snapshot->isSuccessful());
        }, endStreamWith: null);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    public function status(string $clientRequestId): JsonResponse
    {
        if (! Str::isUuid($clientRequestId)) {
            abort(404);
        }

        $userId = (int) auth('api')->id();
        $turn = CourseChatTurn::query()
            ->where('user_id', $userId)
            ->where('client_request_id', $clientRequestId)
            ->first();
        if (! $turn) {
            if ($this->turns->hasUsageForRequest($userId, $clientRequestId)) {
                return $this->expiredResponse();
            }
            abort(404);
        }
        if ($turn->hasExpired()) {
            return $this->expiredResponse();
        }

        if ($turn->status === CourseChatTurn::COMPLETED) {
            return $this->responses->success([
                'message' => (string) $turn->answer,
                'unavailable' => false,
                'can_retry' => false,
                'retry_after_seconds' => 0,
                'client_request_id' => (string) $turn->client_request_id,
                'turn_status' => CourseChatTurn::COMPLETED,
            ], 'تم استلام الرد');
        }

        if (in_array($turn->status, [CourseChatTurn::QUEUED, CourseChatTurn::STREAMING], true)) {
            $partial = $turn->status === CourseChatTurn::STREAMING
                ? trim((string) $turn->answer)
                : '';

            return $this->responses->success([
                'message' => $partial !== ''
                    ? $partial
                    : "نجهز إجابتك الآن\nستظهر خلال لحظات",
                'partial' => $partial !== '',
                'unavailable' => false,
                'can_retry' => true,
                'retry_after_seconds' => $partial !== '' ? 1 : 2,
                'event_stream' => true,
                'poll_window_seconds' => $this->pollWindowSeconds(),
                'client_request_id' => (string) $turn->client_request_id,
                'turn_status' => (string) $turn->status,
            ], 'نجهز إجابتك الآن', 200, ['code' => 'chat_answer_in_progress']);
        }

        if ($turn->status === CourseChatTurn::CANCELLED) {
            return $this->cancelledResponse($turn);
        }

        $failureCode = (string) ($turn->error_code ?: 'chat_turn_failed');
        if (in_array($failureCode, [AiChatDailyLimitReachedException::ERROR_CODE, 'chat_lesson_locked', StudentCoachPausedException::CODE, 'chat_plan_limit_reached'], true) && ! $this->failedAnswerText($turn)) {
            return $this->terminalFailureResponse($turn, $clientRequestId);
        }
        $failure = $this->failurePolicy->describe($failureCode);
        $failedAnswer = $this->failedAnswerText($turn);

        return $this->responses->success([
            'message' => $failedAnswer ?? ($failure['can_retry']
                ? "لم تكتمل الإجابة السابقة\nأرسل السؤال مرة أخرى"
                : 'تعذّر تأكيد نتيجة الإجابة السابقة'),
            'partial' => $failedAnswer !== null,
            'unavailable' => true,
            'failure_category' => $failure['category'],
            'can_retry' => $failure['can_retry'],
            'retry_after_seconds' => $failure['retry_after_seconds'],
            'client_request_id' => (string) $turn->client_request_id,
            'turn_status' => (string) $turn->status,
        ], 'لم تكتمل الإجابة', 200, ['code' => $failureCode]);
    }

    /** Preserve a safe streamed checkpoint without presenting it as complete. */
    private function failedAnswerText(CourseChatTurn $turn): ?string
    {
        $partial = trim((string) $turn->answer);

        return $partial !== ''
            ? $partial."\n\nتوقف الرد قبل أن يكتمل"
            : null;
    }

    public function cancel(string $clientRequestId): JsonResponse
    {
        if (! Str::isUuid($clientRequestId)) {
            abort(404);
        }
        $state = $this->turns->cancelForUser((int) auth('api')->id(), $clientRequestId);
        if ($state === 'expired') {
            return $this->expiredResponse();
        }
        if ($state === 'not_found') {
            abort(404);
        }
        $cancelled = $state === 'cancelled';
        $code = $cancelled
            ? 'chat_turn_cancelled'
            : match ($state) {
                'not_cancellable' => 'chat_turn_completed',
                'terminal' => 'chat_turn_closed',
                default => 'provider_call_in_progress',
            };

        if ($cancelled) {
            return $this->responses->success(null, 'تم الإيقاف', 200, ['code' => $code]);
        }

        return $this->responses->error(match ($state) {
            'not_cancellable' => 'اكتمل الرد بالفعل',
            'terminal' => 'انتهت المحاولة بالفعل',
            default => 'بدأ تجهيز الرد بالفعل',
        }, 409, null, ['code' => $code]);
    }

    public function sendForCourse(
        Request $request,
        Course $course,
        CourseEntitlementService $access
    ): JsonResponse {
        $validated = $request->validate([
            'message' => 'nullable|string|max:16000|required_without:attachment_ids',
            'attachment_ids' => 'nullable|array|max:'.CoachMessageLimits::attachmentsPerMessage().'|required_without:message',
            'attachment_ids.*' => 'required|uuid|distinct',
            'client_request_id' => 'nullable|uuid',
            'lesson_id' => 'nullable|integer|exists:lessons,id',
        ]);

        $user = auth('api')->user();
        if (! $course->isPublishedForLearning()) {
            return $this->responses->error('هذا الكورس غير متاح الآن', 404, null, ['code' => 'course_not_available']);
        }
        if (! $access->hasLearningAccess($user->id, $course->id)) {
            return $this->responses->error('افتح الكورس أولًا لإرسال سؤالك', 403, null, ['code' => 'course_access_required']);
        }
        $enrollment = $access->activeChatEnrollmentFor(
            (int) $user->id,
            (int) $course->id
        );
        if (! $enrollment) {
            return $this->responses->error("اشتراكك لا يشمل الشات\nقم بترقية اشتراكك وادفع فرق السعر فقط", 403, null, ['code' => 'chat_upgrade_required']);
        }

        $attachmentIds = array_values($validated['attachment_ids'] ?? []);
        sort($attachmentIds);
        $question = UnicodeText::clean((string) ($validated['message'] ?? ''));
        if ($question === '' && $attachmentIds !== []) {
            $question = 'راجع المرفق';
        }
        if ($question === '') {
            return $this->responses->error('اكتب سؤالك الأول', 422, null, ['code' => 'empty_chat_message']);
        }
        if (UnicodeText::graphemeLength($question) > CoachMessageLimits::courseQuestionLength()) {
            return $this->responses->error('الرسالة أطول من الحد المتاح', 422, null, ['code' => 'chat_message_too_long']);
        }

        $clientRequestId = (string) ($validated['client_request_id'] ?? Str::uuid());
        $language = RoknLocale::normalize($user->preferred_locale)
            ?? RoknLocale::normalize(app()->getLocale())
            ?? RoknLocale::ARABIC;
        $promptVersion = $this->promptContext->version($course);
        $questionHash = hash('sha256', $question.'|'.implode('|', $attachmentIds));

        $lesson = null;
        $lessonId = null;
        if (! empty($validated['lesson_id'])) {
            $lesson = $this->promptContext->currentLesson((int) $validated['lesson_id'], $course);
            if (! $lesson) {
                return $this->responses->error('المقطع المختار لا ينتمي إلى هذا الكورس', 422, null, ['code' => 'lesson_course_mismatch']);
            }
            if (! $this->promptContext->canUseLesson($user, $lesson)) {
                return $this->responses->error(self::LESSON_LOCKED_MESSAGE, 403, null, ['code' => 'chat_lesson_locked']);
            }
            $lessonId = (int) $lesson->id;
        }

        $requestContext = [
            'course_id' => (int) $course->id,
            'question_hash' => $questionHash,
            'lesson_id' => $lessonId,
            'language' => $language,
            'prompt_version' => $promptVersion,
            'scope_policy' => AiPromptPolicy::COURSE_CHAT_SCOPE,
            'attachment_count' => count($attachmentIds),
        ];
        $planTerms = $this->accessPlans->termsForEnrollment($enrollment);
        if (! $planTerms) {
            return $this->responses->error("اشتراكك لا يشمل الشات\nقم بترقية اشتراكك وادفع فرق السعر فقط", 403, null, ['code' => 'chat_upgrade_required']);
        }
        $attachmentContract = $this->requests->attachmentContract($planTerms);
        if ($attachmentIds !== [] && (
            ! $attachmentContract['enabled']
            || count($attachmentIds) > $attachmentContract['max_files']
        )) {
            return $this->responses->error('المرفقات غير متاحة في فئتك الحالية', 403, null, ['code' => 'chat_attachments_not_included']);
        }
        $admission = $this->admission->admit(
            $user, $course, $enrollment, $lessonId,
            $clientRequestId, $question, $language, $promptVersion, $attachmentIds, $requestContext,
            AiConsentService::onDemand($request)
        );
        $turn = $admission->turn;
        if ($admission->state === StudentCoachPausedException::CODE) {
            return $this->responses->error(StudentCoachPausedException::MESSAGE, 403, null, ['code' => StudentCoachPausedException::CODE]);
        }
        if ($admission->state === 'expired') {
            return $this->expiredResponse();
        }
        if ($admission->state === 'completed') {
            return $this->completedResponse((string) $admission->answer, $clientRequestId);
        }
        if ($admission->state === 'terminal') {
            return $this->terminalFailureResponse($turn, $clientRequestId);
        }
        if ($admission->state === 'identity_conflict') {
            return $this->responses->error('تعذر استكمال هذا الطلب', 409, null, [
                'code' => 'chat_request_identity_conflict',
            ]);
        }
        if (in_array($admission->state, ['in_progress', 'streaming'], true)) {
            $turn = $turn?->fresh() ?? $turn;
            if ($turn?->status === CourseChatTurn::COMPLETED) {
                return $this->completedResponse((string) $turn->answer, $clientRequestId);
            }
            if (in_array($turn?->status, [CourseChatTurn::FAILED, CourseChatTurn::CANCELLED], true)) {
                return $this->terminalFailureResponse($turn, $clientRequestId);
            }

            return $this->gracefulUnavailable(
                "نجهز إجابتك الآن\nستظهر خلال لحظات", 3,
                'chat_answer_in_progress', $clientRequestId,
                (string) ($turn?->status ?: CourseChatTurn::QUEUED)
            );
        }
        $result = $this->dispatcher->dispatch(
            $turn, $enrollment, $course, $lesson, $question, $clientRequestId,
            $requestContext, $planTerms, $admission->attachments,
        );

        return $this->gracefulUnavailable(
            $result->message, $result->retryAfter, $result->code, $clientRequestId, $result->status
        );
    }

    private function expiredResponse(): JsonResponse
    {
        return $this->responses->error(
            'انتهت مدة حفظ الرد',
            410,
            null,
            ['code' => 'chat_turn_expired'],
            ['Cache-Control' => 'private, no-store']
        );
    }

    private function completedResponse(
        string $answer,
        string $clientRequestId
    ): JsonResponse {
        return $this->responses->success([
            'message' => $answer,
            'unavailable' => false,
            'can_retry' => false,
            'retry_after_seconds' => 0,
            'client_request_id' => $clientRequestId,
            'turn_status' => 'completed',
        ], 'تم استلام الرد');
    }

    private function gracefulUnavailable(
        string $message,
        int $retryAfter,
        string $code,
        ?string $clientRequestId = null,
        string $turnStatus = 'failed'
    ): JsonResponse {
        $inProgress = in_array($turnStatus, [
            CourseChatTurn::QUEUED,
            CourseChatTurn::STREAMING,
        ], true);
        $failure = $inProgress
            ? ['category' => 'in_progress', 'can_retry' => true, 'retry_after_seconds' => max(1, $retryAfter)]
            : $this->failurePolicy->describe($code);

        return $this->responses->success([
            'message' => $message,
            'unavailable' => ! $inProgress,
            'failure_category' => $failure['category'],
            'can_retry' => $failure['can_retry'],
            'retry_after_seconds' => $inProgress
                ? max(1, $retryAfter)
                : $failure['retry_after_seconds'],
            'event_stream' => $inProgress,
            'poll_window_seconds' => $inProgress
                ? $this->pollWindowSeconds()
                : null,
            'client_request_id' => $clientRequestId,
            'turn_status' => $turnStatus,
        ], $inProgress ? 'نجهز إجابتك الآن' : 'تعذّر الرد الآن', 200, ['code' => $code]);
    }

    private function terminalFailureResponse(
        ?CourseChatTurn $turn,
        string $clientRequestId
    ): JsonResponse {
        if ($turn?->status === CourseChatTurn::CANCELLED) {
            return $this->cancelledResponse($turn);
        }

        $code = (string) ($turn?->error_code ?: 'chat_turn_failed');
        $failure = $this->failurePolicy->describe($code);
        $message = match ($code) {
            AiChatDailyLimitReachedException::ERROR_CODE => CourseChatDispatchResult::DAILY_LIMIT_MESSAGE,
            'chat_lesson_locked' => self::LESSON_LOCKED_MESSAGE,
            StudentCoachPausedException::CODE => StudentCoachPausedException::MESSAGE,
            'chat_plan_limit_reached' => 'استخدمت رسائل الشات المتاحة في اشتراكك',
            default => $failure['can_retry']
                ? "لم تكتمل الإجابة السابقة\nأرسل السؤال مرة أخرى"
                : 'تعذّر تأكيد نتيجة الإجابة السابقة',
        };

        return $this->gracefulUnavailable(
            $message,
            $failure['retry_after_seconds'],
            $code,
            $clientRequestId,
            'failed'
        );
    }

    private function cancelledResponse(CourseChatTurn $turn): JsonResponse
    {
        return $this->responses->success([
            'message' => 'تم إيقاف الرد',
            'unavailable' => false,
            'can_retry' => false,
            'retry_after_seconds' => 0,
            'client_request_id' => (string) $turn->client_request_id,
            'turn_status' => CourseChatTurn::CANCELLED,
        ], 'تم إيقاف الرد', 200, ['code' => (string) ($turn->error_code ?: 'learner_cancelled')]);
    }

    /** Keep the foreground owner alive until the worker or stale-turn repair can decide. */
    private function pollWindowSeconds(): int
    {
        $queuedWindow = CourseChatTurn::queuedGraceSeconds() + 5;
        $providerWindow = CourseChatTurn::streamingGraceSeconds() + 5;

        return min(110, max($queuedWindow, $providerWindow));
    }
}
