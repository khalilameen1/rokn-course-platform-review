<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\CourseCheckoutRejected;
use App\Models\Course;
use App\Models\User;

/** Calculates immutable checkout terms without charging or enrolling anyone. */
final readonly class CourseCheckoutQuoteService
{
    public function __construct(
        private CourseAccessPlanService $plans,
        private CoursePlanUpgradeEligibilityService $upgrades,
        private CourseEntitlementService $access,
        private CourseCashQuote $prices
    ) {}

    public function calculate(User $user, array $input): array
    {
        if (! $user->active) {
            throw new CourseCheckoutRejected(CourseCheckoutRejected::ACCOUNT_INACTIVE);
        }
        $course = Course::query()->sharedLock()->findOrFail($input['course_id']);
        // Same lock order as purchase/publish, held by the surrounding intent
        // transaction through validation and the final wallet debit.
        $course->accessPlans()->sharedLock()->get();
        $mode = $input['mode'] ?? 'purchase';
        if ($mode === 'upgrade' ? ! $course->isPublishedForLearning() : ! $course->isAvailableForNewPurchase()) {
            throw new CourseCheckoutRejected(CourseCheckoutRejected::COURSE_NOT_AVAILABLE);
        }
        $code = $input['access_plan_code'];
        $enrollment = $this->access->activeEnrollmentFor((int) $user->id, (int) $course->id);
        if ($mode === 'upgrade') {
            if (! $enrollment || (int) $enrollment->course_id !== (int) $course->id
                || ! $this->access->hasLearningAccess((int) $user->id, (int) $course->id)) {
                throw new CourseCheckoutRejected(CourseCheckoutRejected::COURSE_ACCESS_REQUIRED);
            }
            $plan = $this->upgrades->targetPlan($course, $enrollment, $code, $input['required_feature'] ?? null);
            if (! $plan) {
                throw new CourseCheckoutRejected(CourseCheckoutRejected::FULL_TRACK_UPGRADE_NOT_AVAILABLE);
            }
        } else {
            if ($enrollment) {
                throw new CourseCheckoutRejected(CourseCheckoutRejected::COURSE_ACCESS_CHANGED);
            }
            $plan = $this->plans->selectedPlan($course, $code);
        }
        $requiredFeature = $input['required_feature'] ?? null;
        if ($requiredFeature !== null) {
            $capabilities = $this->plans->publicPayload($plan);
            $available = match ($requiredFeature) {
                'certificate' => (bool) $capabilities['certificate_enabled'],
                'chat' => (bool) ($capabilities['chat_enabled'] ?? false)
                    && (int) ($capabilities['chat_message_limit'] ?? 0) > 0,
                'project_submission' => (bool) ($capabilities['projects_enabled'] ?? false),
                'project_discussion' => (bool) ($capabilities['projects_enabled'] ?? false)
                    && (bool) ($capabilities['project_thread_reply_enabled'] ?? false)
                    && (int) ($capabilities['project_message_limit'] ?? 0) > 0,
                default => false,
            };
            if (! $available) {
                throw new CourseCheckoutRejected(CourseCheckoutRejected::CHECKOUT_FEATURE_UNAVAILABLE);
            }
        }
        return $this->prices->terms($user, $course, $plan, $enrollment, $input);
    }

    public function commercialHash(array $terms): string
    {
        return hash('sha256', json_encode(array_intersect_key($terms, array_flip([
            'course_id', 'course_revision', 'channel', 'funding_mode', 'access_plan_code', 'mode', 'required_feature',
            'original_price', 'final_price', 'discount_amount', 'reward_coin_piastres', 'reward_discount_percent',
            'plan_contract', 'enrollment_id', 'enrollment_order_id', 'allocation',
        ])), JSON_THROW_ON_ERROR));
    }
}
