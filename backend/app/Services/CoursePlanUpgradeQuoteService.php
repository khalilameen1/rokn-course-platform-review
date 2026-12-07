<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\CourseCheckoutRejected;
use App\Models\Course;
use App\Models\CourseAccessPlan;
use App\Models\CourseEnrollment;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Quotes the upgrade of an existing enrolment to its next paid service plan
 * for the shipped upgrade offer sheet. It never charges: purchasing an
 * upgrade goes through course-checkouts (mode=upgrade) and
 * the same Lunar course order as a new purchase.
 */
final readonly class CoursePlanUpgradeQuoteService
{
    public function __construct(
        private CourseEntitlementService $access,
        private CourseAccessPlanService $plans,
        private CoursePlanUpgradeEligibilityService $upgrades,
        private WalletService $wallet
    ) {}

    /**
     * @return array{already_upgraded: bool, data: array<string, mixed>}
     *
     * @throws \DomainException with a CourseCheckoutRejected code when no upgrade can be quoted
     */
    public function quote(User $user, Course $course, ?string $requestedCode, ?string $requiredFeature): array
    {
        $entitlement = $this->access->entitlementFor((int) $user->id, (int) $course->id);
        if (! $entitlement['has_learning_access']) {
            throw new CourseCheckoutRejected(CourseCheckoutRejected::COURSE_ACCESS_REQUIRED);
        }
        $enrollment = $this->access->activeEnrollmentFor((int) $user->id, (int) $course->id);
        if (! $enrollment) {
            throw new CourseCheckoutRejected(CourseCheckoutRejected::FULL_TRACK_UPGRADE_NOT_AVAILABLE);
        }

        $quote = DB::transaction(function () use ($enrollment, $requestedCode, $requiredFeature, $entitlement, $user): array {
            // Readers need a stable published course, not an exclusive one.
            $paidCourse = Course::query()
                ->sharedLock()
                ->findOrFail($enrollment->course_id);
            $enrollment->setRelation('course', $paidCourse);
            $offers = $this->upgrades->availablePlans($paidCourse, $enrollment, $requiredFeature);
            $offerCodes = $offers->pluck('code')->values()->all();
            if (! $requestedCode && $offers->isEmpty()) {
                if ($requiredFeature === null && $entitlement['chat_available']) {
                    return ['already_upgraded' => true, 'course' => $paidCourse,
                        'terms' => $this->plans->termsForEnrollment($enrollment), 'available_plan_codes' => []];
                }

                return ['already_upgraded' => false, 'payload' => [
                    ...$this->quotePayload($user->fresh(), $paidCourse, 0),
                    'upgrade_available' => false, 'available_plan_codes' => [],
                ]];
            }
            $targetPlan = $this->targetPlan($paidCourse, $enrollment, $requestedCode, $requiredFeature);

            if ($entitlement['chat_available'] && ! $targetPlan) {
                return [
                    'already_upgraded' => true,
                    'course' => $paidCourse,
                    'terms' => $this->plans->termsForEnrollment($enrollment),
                    'available_plan_codes' => $offerCodes,
                ];
            }

            $price = $targetPlan ? CourseCashQuote::priceInPiastres($targetPlan, $enrollment) : null;
            if ($price === null) {
                throw new CourseCheckoutRejected(CourseCheckoutRejected::FULL_TRACK_UPGRADE_NOT_PRICED);
            }

            return [
                'already_upgraded' => false,
                'payload' => [
                    ...$this->quotePayload($user->fresh(), $paidCourse, $price, $targetPlan),
                    'upgrade_available' => true,
                    'available_plan_codes' => $offerCodes,
                ],
            ];
        }, 3);

        if ($quote['already_upgraded']) {
            return ['already_upgraded' => true, 'data' => [
                'already_upgraded' => true,
                'upgrade_available' => false,
                'available_plan_codes' => $quote['available_plan_codes'],
                'chat_available' => (bool) $entitlement['chat_available'],
                'certificate_available' => (bool) ($quote['terms']['certificate_enabled'] ?? true),
                'course_revision' => $quote['course']->checkoutRevision(),
            ]];
        }

        return ['already_upgraded' => false, 'data' => $quote['payload']];
    }

    private function targetPlan(
        Course $course,
        CourseEnrollment $enrollment,
        ?string $requestedCode,
        ?string $requiredFeature
    ): ?CourseAccessPlan {
        if (! $requestedCode) {
            return $this->upgrades->availablePlans($course, $enrollment, $requiredFeature)->first();
        }

        return $this->upgrades->targetPlan($course, $enrollment, $requestedCode, $requiredFeature);
    }

    /** @return array<string, mixed> */
    private function quotePayload(User $user, Course $course, int $price, ?CourseAccessPlan $targetPlan = null): array
    {
        $balances = $this->wallet->balances($user);
        return [
            'course_id' => (int) $course->id, 'course_title' => (string) $course->name_ar,
            'course_revision' => $course->checkoutRevision(), 'currency' => 'EGP',
            'upgrade_price' => \App\Support\Money::ofEgp($price)->div(100)->toFloat(),
            'target_plan_code' => $targetPlan?->code, 'target_plan_name' => $targetPlan?->name_ar,
            'target_message_limit' => $targetPlan?->chat_message_limit, 'ai_included' => (bool) $targetPlan?->chat_enabled,
            'total_balance' => $balances['total'], 'spendable_balance' => 0, 'deficit' => 0,
            'reward_contribution_cap_per_course' => 0, 'recommended_packages' => [],
        ];
    }
}
