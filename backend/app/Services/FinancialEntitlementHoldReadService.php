<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\CourseEnrollment;
use App\Models\FinancialEntitlementHold;
use App\Support\FinancialProvenanceSchema;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Reads holds against the purchased course/plan, without credit/reversal/budget services. */
final readonly class FinancialEntitlementHoldReadService
{
    /**
     * @param  Collection<int, int>  $courseIds
     * @return Collection<int, int>
     */
    public function courseIdsHeldForCurrentEnrollment(int $userId, Collection $courseIds): Collection
    {
        if ($courseIds->isEmpty() || ! FinancialProvenanceSchema::available()) {
            return collect();
        }

        return CourseEnrollment::query()
            ->where('user_id', $userId)
            ->whereIn('course_id', $courseIds)
            ->whereExists($this->currentCourseHolds()->toBase())
            ->pluck('course_id');
    }

    /** @param Builder<CourseEnrollment> $query @return Builder<CourseEnrollment> */
    public function withoutCurrentCourseHold(Builder $query): Builder
    {
        return FinancialProvenanceSchema::available()
            ? $query->whereNotExists($this->currentCourseHolds()->toBase())
            : $query;
    }

    /**
     * @param  Collection<int, int>  $courseIds
     * @return Collection<int, FinancialEntitlementHold>
     */
    public function activeForCourses(int $userId, Collection $courseIds): Collection
    {
        return $courseIds->isNotEmpty() && FinancialProvenanceSchema::available()
            ? $this->activeHolds($userId)->whereIn('course_id', $courseIds)
                ->get(['course_id', 'course_order_id', 'entitlement_scope'])
            : collect();
    }

    /**
     * @param  Collection<int, FinancialEntitlementHold>  $holds
     * @param  list<string>  $scopes
     */
    public function hasLoadedHold(CourseEnrollment $enrollment, Collection $holds, array $scopes): bool
    {
        if (! $enrollment->order_id) {
            return false;
        }

        $planOrderId = (int) ($enrollment->access_plan_order_id ?: $enrollment->order_id);

        return $holds->contains(function (FinancialEntitlementHold $hold) use ($enrollment, $scopes, $planOrderId): bool {
            if ((int) $hold->course_id !== (int) $enrollment->course_id
                || ! in_array($hold->entitlement_scope, $scopes, true)) {
                return false;
            }

            $orderId = $hold->entitlement_scope === 'course' ? (int) $enrollment->order_id : $planOrderId;

            return (int) $hold->course_order_id === $orderId;
        });
    }

    /** @param list<string> $scopes */
    public function enrollmentHasActiveHold(
        CourseEnrollment $enrollment,
        array $scopes = ['course']
    ): bool {
        if (! FinancialProvenanceSchema::available() || ! $enrollment->order_id) {
            return false;
        }
        $hasCourseScope = in_array('course', $scopes, true);
        $planScopes = array_values(array_intersect($scopes, ['chat', 'plan']));
        $planOrderId = (int) ($enrollment->access_plan_order_id ?: $enrollment->order_id);
        if (! $hasCourseScope && ($planScopes === [] || $planOrderId <= 0)) {
            return false;
        }

        return $this->activeHolds((int) $enrollment->user_id)
            ->where('course_id', $enrollment->course_id)
            ->whereIn('entitlement_scope', $scopes)
            ->where(function (Builder $orders) use (
                $enrollment,
                $hasCourseScope,
                $planScopes,
                $planOrderId
            ): void {
                if ($hasCourseScope) {
                    $orders->where(fn (Builder $course) => $this->forCourseOrder($course, (int) $enrollment->order_id));
                }

                if ($planScopes !== [] && $planOrderId > 0) {
                    $method = $hasCourseScope ? 'orWhere' : 'where';
                    $orders->{$method}(function (Builder $plan) use ($planOrderId, $planScopes): void {
                        $plan->whereIn('entitlement_scope', $planScopes)
                            ->where('course_order_id', $planOrderId);
                    });
                }
            })
            ->exists();
    }

    /** @return Builder<FinancialEntitlementHold> */
    private function currentCourseHolds(): Builder
    {
        return $this->forCourseOrder(
            $this->activeHolds(DB::raw('course_enrollments.user_id'))
                ->where('course_id', DB::raw('course_enrollments.course_id')),
            DB::raw('course_enrollments.order_id')
        )->selectRaw('1');
    }

    /** @return Builder<FinancialEntitlementHold> */
    private function activeHolds(int|Expression $userId): Builder
    {
        return FinancialEntitlementHold::query()->where('user_id', $userId)
            ->where('status', FinancialEntitlementHold::STATUS_ACTIVE);
    }

    /** @param Builder<FinancialEntitlementHold> $query @return Builder<FinancialEntitlementHold> */
    private function forCourseOrder(Builder $query, int|Expression $orderId): Builder
    {
        return $query->where('entitlement_scope', 'course')->where('course_order_id', $orderId);
    }
}
