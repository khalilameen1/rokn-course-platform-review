<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\CourseAccessPlan;
use App\Models\CourseEnrollment;
use App\Models\Order;
use DateTimeInterface;

/**
 * Writes course access for purchases, upgrades, grants and financial holds.
 * Callers own the transaction and hold the learner lock before changing access.
 */
final readonly class CourseEnrollmentWriter
{
    public function __construct(private AiEntitlementBudgetService $aiBudget) {}

    public function lockedFor(int $userId, int $courseId): ?CourseEnrollment
    {
        return CourseEnrollment::query()
            ->where('user_id', $userId)
            ->where('course_id', $courseId)
            ->lockForUpdate()
            ->first();
    }

    /**
     * Course purchase. The purchased plan becomes the enrollment's plan and
     * order lineage; re-buying over an existing row starts a fresh AI
     * entitlement cycle and restarts access_granted_at.
     *
     * @param  array<string, mixed>  $planSnapshot
     */
    public function grantPurchasedPlan(
        ?CourseEnrollment $existing,
        int $userId,
        int $courseId,
        Order $order,
        CourseAccessPlan $plan,
        array $planSnapshot
    ): CourseEnrollment {
        $enrollment = $existing ?: new CourseEnrollment([
            'user_id' => $userId,
            'course_id' => $courseId,
        ]);
        if ($existing) {
            $this->aiBudget->resetForNewPurchase($existing);
        }
        $enrollment->fill([
            'order_id' => $order->id,
            'access_plan_order_id' => $order->id,
            'access_plan_id' => $plan->id,
            'access_plan_snapshot' => $planSnapshot,
            'enrolled_at' => $enrollment->enrolled_at ?: now(),
            'expires_at' => null,
            'is_active' => true,
            'access_granted_at' => now(),
        ])->save();

        return $enrollment;
    }

    /**
     * Course-code access captures the lowest published plan as a receipt,
     * so chat, projects and certificate follow what that plan allows. A paid
     * plan never carries over to a code grant; completion facts and consumed
     * AI usage are kept, while reservations leave the old entitlement before
     * its source changes. A course that publishes no plan is still opened,
     * watch-only.
     *
     * @return array{enrollment: CourseEnrollment, created: bool}
     */
    public function grantCourseCode(int $userId, int $courseId, Order $order): array
    {
        $planFields = [
            'access_plan_order_id' => $order->access_plan_id !== null ? $order->id : null,
            'access_plan_id' => $order->access_plan_id,
            'access_plan_snapshot' => $order->access_plan_snapshot,
        ];
        $enrollment = $this->lockedFor($userId, $courseId);
        if ($enrollment) {
            $this->aiBudget->cancelOutstandingReservations($enrollment, 'course_code_replaced_entitlement');
            $enrollment->forceFill($planFields + [
                'order_id' => $order->id,
                'is_active' => true,
                'access_granted_at' => now(),
                'expires_at' => null,
            ])->save();

            return ['enrollment' => $enrollment, 'created' => false];
        }

        $enrollment = CourseEnrollment::query()->create($planFields + [
            'user_id' => $userId,
            'course_id' => $courseId,
            'order_id' => $order->id,
            'enrolled_at' => now(),
            'is_active' => true,
            'access_granted_at' => now(),
        ]);

        return ['enrollment' => $enrollment, 'created' => true];
    }

    /**
     * Paid plan upgrade of an already active enrollment. Learning lineage
     * (order_id), activity, expiry and the AI budget rows stay untouched.
     *
     * @param  array<string, mixed>  $planSnapshot
     */
    public function applyPlanUpgrade(
        CourseEnrollment $enrollment,
        Order $order,
        CourseAccessPlan $plan,
        array $planSnapshot
    ): void {
        $enrollment->forceFill([
            'access_plan_order_id' => $order->id,
            'access_plan_id' => $plan->id,
            'access_plan_snapshot' => $planSnapshot,
            'access_granted_at' => now(),
        ])->save();
    }

    /**
     * A reversed payment suspends the course it funded. The stamped
     * updated_at is the hold's evidence: reinstatement only reopens the row
     * this exact suspension closed.
     */
    public function suspendForReversedPayment(CourseEnrollment $enrollment, DateTimeInterface $at): void
    {
        // The financial hold must match this timestamp even when it equals the enrollment's original updated_at.
        CourseEnrollment::withoutTimestamps(function () use ($enrollment, $at): void {
            $enrollment->forceFill([
                'is_active' => false,
                'updated_at' => $at,
            ])->save();
        });
    }

    /** The reversal was resolved in the learner's favour. */
    public function reinstateAfterRestoredPayment(CourseEnrollment $enrollment): void
    {
        $enrollment->forceFill(['is_active' => true])->save();
    }

    /**
     * Move the enrollment's plan to another order in the same upgrade lineage
     * (back to the parent when an upgrade payment is reversed, forward again
     * when it is restored). Outstanding AI reservations are cancelled first
     * because they were priced under the plan being left.
     */
    public function reassignPlanOrder(
        CourseEnrollment $enrollment,
        Order $planOrder,
        string $reason,
        ?DateTimeInterface $at = null
    ): void {
        $this->aiBudget->cancelOutstandingReservations($enrollment, $reason);
        $enrollment->forceFill([
            'access_plan_order_id' => $planOrder->id,
            'access_plan_id' => $planOrder->access_plan_id,
            'access_plan_snapshot' => $planOrder->access_plan_snapshot,
        ] + ($at ? ['updated_at' => $at] : []))->save();
    }
}
