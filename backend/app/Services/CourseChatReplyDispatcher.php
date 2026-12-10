<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\AiChatDailyLimitReachedException;
use App\Exceptions\AiPlanLimitReachedException;
use App\Exceptions\AiProviderExposureLimitReachedException;
use App\Exceptions\AiProviderUnavailableException;
use App\Exceptions\StudentCoachPausedException;
use App\Jobs\GenerateCourseChatReply;
use App\Models\Course;
use App\Models\CourseChatTurn;
use App\Models\CourseEnrollment;
use App\Models\Lesson;
use App\Support\AiRequestTokenEstimate;
use App\Support\DurableJobDispatch;
use Illuminate\Support\Collection;

final class CourseChatReplyDispatcher
{
    public function __construct(
        private readonly CourseChatTurnService $turns,
        private readonly CourseChatPromptContextService $promptContext,
        private readonly AiFailurePolicy $failurePolicy,
        private readonly AiInputAttachmentService $attachments,
        private readonly AiEntitlementBudgetService $entitlementBudget,
    ) {}

    public function dispatch(
        CourseChatTurn $turn,
        CourseEnrollment $enrollment,
        Course $course,
        ?Lesson $lesson,
        string $question,
        string $clientRequestId,
        array $requestContext,
        array $planTerms,
        Collection $claimedAttachments,
    ): CourseChatDispatchResult {
        // A retry may find a turn created before a policy change, with no
        // reservation yet. Keep its ledger identity and prepare fresh context.
        $promptVersion = $requestContext['prompt_version'];
        $requestContext['prompt_version'] = $turn->prompt_version;
        $requestContext['lesson_id'] = $turn->lesson_id;
        // History is server-owned and scoped to this user/course/lesson. A
        // client cannot inject another account's transcript or turn a local
        // cache corruption into model context.
        try {
            $history = $this->turns->context(
                (int) $enrollment->user_id,
                (int) $course->id,
                $requestContext['lesson_id'],
                $requestContext['language'],
                $promptVersion,
                (int) $turn->id,
                4000
            );
            // Provider routing is an operations policy. An immutable purchase
            // receipt may grant chat capacity, but must never carry an old
            // moderator-selected model into a learner request.
            $model = $this->promptContext->model();
            $messages = $this->promptContext->messages($course, $question, $lesson, $history);
        } catch (AiProviderUnavailableException $exception) {
            report($exception);
            $code = $this->failurePolicy->providerCode($exception);
            $closed = $this->turns->failBeforeDispatch($turn, $code);
            if (! $closed) {
                return CourseChatDispatchResult::queued(3);
            }

            return new CourseChatDispatchResult(
                "تعذّر الرد الآن\nحاول لاحقًا",
                0,
                $code,
            );
        } catch (\Throwable $exception) {
            report($exception);
            $closed = $this->turns->failBeforeDispatch(
                $turn,
                'chat_preparation_failed'
            );
            if (! $closed) {
                return CourseChatDispatchResult::queued(3);
            }

            return new CourseChatDispatchResult(
                "تعذّر الرد الآن\nحاول لاحقًا",
                45,
                'ai_temporarily_unavailable',
            );
        }
        $maxTokens = AiRequestTokenEstimate::courseChatOutputEstimate($planTerms);
        $estimatedTokens = AiRequestTokenEstimate::forContents(
            array_column($messages, 'content'),
            $maxTokens,
            $this->attachments->estimatedInputTokens($claimedAttachments)
        );
        $event = null;
        try {
            $event = $this->entitlementBudget->reserve(
                $enrollment,
                'course_chat',
                $estimatedTokens,
                $model,
                $clientRequestId
            );
            if (! $event) {
                throw new AiPlanLimitReachedException('Chat is not included in this plan.');
            }

            DurableJobDispatch::now(new GenerateCourseChatReply(
                (int) $turn->id,
                (int) $enrollment->id,
                $model,
                $messages,
                (float) config('openrouter.temperature', 0.35),
                $maxTokens,
                $requestContext
            ));
        } catch (AiChatDailyLimitReachedException) {
            $this->turns->failBeforeDispatch($turn, AiChatDailyLimitReachedException::ERROR_CODE);

            return new CourseChatDispatchResult(
                CourseChatDispatchResult::DAILY_LIMIT_MESSAGE,
                0,
                AiChatDailyLimitReachedException::ERROR_CODE,
            );
        } catch (StudentCoachPausedException) {
            $this->turns->failBeforeDispatch($turn, StudentCoachPausedException::CODE);

            return new CourseChatDispatchResult(StudentCoachPausedException::MESSAGE, 0, StudentCoachPausedException::CODE);
        } catch (AiPlanLimitReachedException) {
            $this->turns->failBeforeDispatch(
                $turn,
                'chat_plan_limit_reached'
            );

            return new CourseChatDispatchResult(
                "استخدمت كل رسائلك\nقم بترقية اشتراكك للحصول على رسائل أكثر وادفع فرق السعر فقط",
                1,
                'chat_plan_limit_reached',
            );
        } catch (AiProviderExposureLimitReachedException) {
            $this->turns->failBeforeDispatch(
                $turn,
                'ai_temporarily_unavailable'
            );

            return new CourseChatDispatchResult(
                "تعذر إرسال السؤال الآن\nحاول بعد قليل",
                30,
                'ai_temporarily_unavailable',
            );
        } catch (AiProviderUnavailableException $exception) {
            report($exception);
            $code = $this->failurePolicy->providerCode($exception);
            if ($event?->status === 'reserved') {
                $this->entitlementBudget->release($event, 'course_chat_dispatch_failed');
            }
            $this->turns->failBeforeDispatch($turn, $code);

            return new CourseChatDispatchResult(
                "تعذّر الرد الآن\nحاول لاحقًا",
                0,
                $code,
            );
        } catch (\Throwable $exception) {
            report($exception);
            if ($event?->status === 'reserved') {
                $this->entitlementBudget->release($event, 'course_chat_dispatch_failed');
            }
            $this->turns->failBeforeDispatch(
                $turn,
                'chat_dispatch_failed'
            );

            return new CourseChatDispatchResult(
                "تعذر إرسال السؤال الآن\nحاول مرة أخرى",
                3,
                'chat_dispatch_failed',
            );
        }

        return CourseChatDispatchResult::queued(2);
    }
}
