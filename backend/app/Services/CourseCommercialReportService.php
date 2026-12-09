<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Course;
use App\Models\CourseAccessPlan;
use App\Models\CourseEnrollment;
use App\Models\Order;
use App\Support\DatabaseCapabilities;
use App\Support\EnrollmentSource;
use App\Support\Money;
use App\Support\ReportPeriod;
use App\Support\RoknLocale;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** Builds the administrator's auditable learner and cash-attribution report. */
final class CourseCommercialReportService
{
    public function __construct(
        private readonly CourseCostReportService $costs,
        private readonly CourseFinancialLedgerReportService $ledger,
        private readonly CourseCashAttributionService $cash,
        private readonly CommercialLearnerSummaryService $summaries,
        private readonly CoursePlanHistoryReportService $plans
    ) {}

    /** @return array<string, mixed> */
    public function forCourse(Course $course, ?ReportPeriod $period = null, bool $withComparisons = true): array
    {
        $enrollments = $this->orderedEnrollments($course)->with('user')->get();
        $report = $this->accountingReport($course, $period, $withComparisons, detailUsers: $enrollments->pluck('user_id'));
        $report['rows'] = $this->displayRows($report['rows'], $enrollments);

        return $report;
    }

    public function forCoursePage(Course $course, ReportPeriod $period, int $page, int $perPage): array
    {
        $query = $this->orderedEnrollments($course)->with('user');
        $total = $query->count();
        $page = min(max(1, $page), max(1, (int) ceil($total / $perPage)));
        $students = $query->paginate($perPage, ['*'], 'commercial_page', $page, $total);
        $report = $this->accountingReport($course, $period, detailUsers: $students->getCollection()->pluck('user_id'));
        $students->setCollection($this->displayRows($report['rows'], $students->getCollection()));
        unset($report['rows']);
        $report['student_rows'] = $students;

        return $report;
    }

    /** @return Builder<CourseEnrollment> */
    private function orderedEnrollments(Course $course): Builder
    {
        return CourseEnrollment::query()->where('course_id', $course->id)
            ->orderByDesc('is_active')->orderByDesc('access_granted_at')->orderBy('id');
    }

    private function displayRows(Collection $facts, Collection $enrollments): Collection
    {
        $byId = $facts->keyBy('enrollment_id');

        return $enrollments->filter(fn (CourseEnrollment $item): bool => $byId->has($item->id))
            ->map(fn (CourseEnrollment $item): array => $byId[$item->id] + ['enrollment' => $item, 'user' => $item->user])
            ->values();
    }

    /** Global ledger facts shared by totals, page details and full exports. */
    public function accountingReport(
        Course $course,
        ?ReportPeriod $period = null,
        bool $withComparisons = true,
        bool $searchNames = false,
        ?Collection $detailUsers = null,
    ): array {
        $period ??= ReportPeriod::fromKey('all');
        $enrollments = $this->enrollmentFacts($course, $searchNames);
        $report = $this->periodReport($course, $enrollments, $period, $detailUsers ?? collect());
        $previousPeriod = $withComparisons ? $period->previous() : null;
        $previous = $previousPeriod === null
            ? null
            : $this->periodReport($course, $enrollments, $previousPeriod, collect());
        $report['comparisons'] = $this->comparisons($report, $previous);
        $previousPlans = $previous['plan_breakdown'] ?? collect();
        foreach ($previousPlans as $code => $priorPlan) {
            if (! $report['plan_breakdown']->has($code)) {
                $emptyMetrics = $this->plans->emptyMetrics();
                foreach ($emptyMetrics as $metric => $_value) {
                    if ($report['plan_breakdown']->contains(fn (array $plan): bool => array_key_exists($metric, $plan['period_metrics']) && $plan['period_metrics'][$metric] === null
                    )) {
                        $emptyMetrics[$metric] = null;
                    }
                }
                $report['plan_breakdown']->put($code, $this->summaries->forRows(collect()) + [
                    'plan_code' => $code, 'plan_name' => $priorPlan['plan_name'],
                    'period_metrics' => $emptyMetrics,
                    'historical_attribution_complete' => ! in_array(null, $emptyMetrics, true),
                ]);
            }
        }
        $report['plan_breakdown'] = $report['plan_breakdown']->map(function (array $plan, string $code) use ($previousPlans, $previousPeriod): array {
            $prior = $previousPlans->get($code);
            if ($prior === null && $previousPeriod !== null) {
                $metrics = $this->plans->emptyMetrics();
                foreach ($metrics as $metric => $_value) {
                    if ($previousPlans->contains(fn (array $previousPlan): bool => array_key_exists($metric, $previousPlan['period_metrics']) && $previousPlan['period_metrics'][$metric] === null
                    )) {
                        $metrics[$metric] = null;
                    }
                }
                $prior = ['period_metrics' => $metrics];
            }
            $plan['comparisons'] = $this->planComparisons($plan, $prior, $previousPeriod !== null);

            return $plan;
        });

        return $report;
    }

    /** Read only contract and eligibility facts; identities and full models belong to display rows. */
    private function enrollmentFacts(Course $course, bool $searchNames, ?Collection $enrollmentIds = null): Collection
    {
        $query = CourseEnrollment::query()->toBase()
            ->from('course_enrollments as e')->where('e.course_id', $course->id)
            ->when($enrollmentIds !== null, fn ($q) => $q->whereIntegerInRaw('e.id', $enrollmentIds))
            ->leftJoin('users as u', 'u.id', '=', 'e.user_id')
            ->leftJoinSub(CourseEnrollment::query()->active()->select('id'), 'active_enrollment', 'active_enrollment.id', '=', 'e.id')
            ->leftJoin('orders as plan_order', fn ($join) => $join->on('plan_order.id', '=', 'e.access_plan_order_id')->whereNull('plan_order.deleted_at'))
            ->leftJoin('orders as initial_order', fn ($join) => $join->on('initial_order.id', '=', 'e.order_id')->whereNull('initial_order.deleted_at'))
            ->select(['e.id', 'e.course_id', 'e.user_id', 'e.order_id', 'e.access_plan_order_id', 'e.access_plan_id', 'e.access_plan_snapshot', 'e.enrolled_at', 'e.created_at'])
            ->selectRaw('CASE WHEN plan_order.id IS NULL THEN initial_order.access_plan_snapshot ELSE plan_order.access_plan_snapshot END AS order_snapshot')
            ->selectRaw('COALESCE(CASE WHEN plan_order.id IS NULL THEN initial_order.approved_at ELSE plan_order.approved_at END, e.access_granted_at) AS purchased_at')
            ->selectRaw("CASE WHEN active_enrollment.id IS NOT NULL AND u.deleted_at IS NULL AND u.active AND LOWER(u.role) = 'client' THEN 1 ELSE 0 END AS active")
            ->orderByDesc('e.is_active')->orderByDesc('e.access_granted_at')->orderBy('e.id');
        if ($searchNames) {
            [$preferred, $fallback] = RoknLocale::isArabic() ? ['name_ar', 'name_en'] : ['name_en', 'name_ar'];
            $legacy = DatabaseCapabilities::hasColumn('users', 'name') ? 'u.name' : "''";
            $query->addSelect('u.email')->selectRaw("COALESCE(NULLIF(TRIM(u.{$preferred}), ''), NULLIF(TRIM(u.{$fallback}), ''), {$legacy}) AS search_name");
        }
        $facts = $query->get();
        $planIds = $facts->pluck('access_plan_id')->filter()->unique();
        $plans = $planIds->isEmpty() ? collect() : CourseAccessPlan::query()->whereIntegerInRaw('id', $planIds)
            ->toBase()->get(['id', 'code', 'name_ar'])->keyBy('id');
        foreach ($facts as $fact) {
            $snapshot = json_decode((string) $fact->access_plan_snapshot, true);
            $fact->snapshot = is_array($snapshot) ? $snapshot : (json_decode((string) $fact->order_snapshot, true) ?? []);
            $fact->plan = $plans->get($fact->access_plan_id);
        }

        return $facts;
    }

    /** @param Collection<int, object> $enrollments */
    private function periodFacts(Course $course, Collection $enrollments, ReportPeriod $period, Collection $detailUsers): array
    {

        $orders = $this->periodOrders($course, $period)->get();
        $allocationsByOrder = $this->cash->allocationsFor($orders);
        $coinAllocationsByOrder = $this->ledger->allocationsForOrders($orders);
        $costReport = $this->costs->forCourse(
            $course,
            $enrollments->pluck('user_id')->map(fn ($id): int => (int) $id),
            $period,
            $detailUsers,
        );
        $rows = $this->learnerRows($enrollments, $detailUsers, $orders, $allocationsByOrder, $coinAllocationsByOrder, $costReport['users']);

        return [
            'rows' => $rows, 'costs' => $costReport, 'orders' => $orders,
            'plans' => $this->plans->forPeriod($course, $period, $orders, $allocationsByOrder, $coinAllocationsByOrder, $rows->groupBy('plan_code')->map(
                fn (Collection $planRows, string $planCode): array => $this->summaries->forRows($planRows) + [
                    'plan_code' => $planCode,
                    'plan_name' => (string) ($planRows->first()['plan_name'] ?? 'إتاحة قديمة'),
                ]
            )),
        ];
    }

    /** @return Builder<Order> */
    private function periodOrders(Course $course, ReportPeriod $period): Builder
    {
        $orders = Order::query()
            ->where('course_id', $course->id)
            ->financiallyEffective()
            ->with('courseCode')
            ->orderBy('approved_at')
            ->orderBy('id');
        $period->apply($orders, 'approved_at');

        return $orders;
    }

    /** @return array<string, int|float> */
    private function discounts(Collection $orders): array
    {
        return [
            'discount_coins' => (int) $orders->whereIn('payment_method', [Order::PAYMENT_METHOD_WALLET, Order::PAYMENT_METHOD_WALLET_COINS])->sum('discount_amount'),
            'discount_egp' => Money::sum($orders->where('payment_method', Order::PAYMENT_METHOD_KASHIER)
                ->reject(fn (Order $order): bool => $order->gateway_settlement_status === 'test_purchase')
                ->pluck('discount_amount'))->toFloat(),
        ];
    }

    /** Keep the established report order and a consistent read across the whole export. */
    public function eachExportRow(Course $course, ReportPeriod $period, callable $write): void
    {
        $course->getConnection()->transaction(function () use ($course, $period, $write): void {
            $this->orderedEnrollments($course)->with('user')->chunk(250, function (Collection $batch) use ($course, $period, $write): void {
                $rows = $this->exportFacts($course, $period, $batch->pluck('id'), withDetails: true);
                $this->displayRows($rows, $batch)->each($write);
            });
        });
    }

    /** @return Collection<int, non-empty-array<string, mixed>> */
    public function exportFacts(Course $course, ReportPeriod $period, Collection $enrollmentIds, bool $searchNames = false, bool $withDetails = false): Collection
    {
        $enrollments = $this->enrollmentFacts($course, $searchNames, $enrollmentIds);
        $users = $enrollments->pluck('user_id')->unique()->values();
        $orders = $this->periodOrders($course, $period)->whereIntegerInRaw('user_id', $users)->get();

        return $this->learnerRows(
            $enrollments, $withDetails ? $users : collect(), $orders,
            $this->cash->allocationsFor($orders), $this->ledger->allocationsForOrders($orders),
            $this->costs->learnerCosts($course, $period, $users, collect())
        );
    }

    /**
     * @param  Collection<int, Order>  $orders
     * @param  Collection<int, array<string, mixed>>  $learnerCosts
     * @return Collection<int, non-empty-array<string, mixed>>
     */
    private function learnerRows(
        Collection $enrollments,
        Collection $detailUsers,
        Collection $orders,
        Collection $allocationsByOrder,
        Collection $coinAllocationsByOrder,
        Collection $learnerCosts
    ): Collection {
        $ordersByUser = $orders->groupBy(fn (Order $order): int => (int) $order->user_id);
        $detailIds = $detailUsers->flip();
        $sourceIds = $enrollments->pluck('order_id')->merge($enrollments->pluck('access_plan_order_id'))->filter()->unique();
        $sourceOrders = $orders->keyBy('id')->only($sourceIds->all());
        // An enrollment's original grant can predate this report period.
        $missingSourceIds = $sourceIds->diff($sourceOrders->keys());
        if ($missingSourceIds->isNotEmpty()) {
            $sourceOrders = $sourceOrders->union(Order::query()
                ->whereIntegerInRaw('id', $missingSourceIds)->financiallyEffective()
                ->with('courseCode')->get()->keyBy('id'));
        }

        return $enrollments->map(function (object $enrollment) use (
            $detailIds,
            $sourceOrders,
            $ordersByUser,
            $allocationsByOrder,
            $coinAllocationsByOrder,
            $learnerCosts
        ): array {
            /** @var Collection<int, Order> $learnerOrders */
            $learnerOrders = $ordersByUser->get((int) $enrollment->user_id, collect());
            $cash = $this->cash->forOrders(
                $learnerOrders,
                $allocationsByOrder,
                $coinAllocationsByOrder
            );
            $snapshot = $enrollment->snapshot;
            $origin = $sourceOrders->get($enrollment->order_id);
            $isCode = $origin?->payment_method === Order::PAYMENT_METHOD_COURSE_CODE;
            $isGrant = $isCode && $origin->courseCode?->isInstitutionalGrant();
            $hasPaidPlan = $sourceOrders->get((int) $enrollment->access_plan_order_id)?->isPaidUpgradeFor(
                (int) $enrollment->order_id,
                (int) $enrollment->user_id,
                (int) $enrollment->course_id,
            ) ?? false;
            $source = match (true) {
                $isGrant => $hasPaidPlan ? EnrollmentSource::GrantWithPurchase : EnrollmentSource::Grant,
                $isCode => $hasPaidPlan ? EnrollmentSource::CodeWithPurchase : EnrollmentSource::CourseCode,
                default => EnrollmentSource::Purchase,
            };

            $cost = $learnerCosts->get(
                (int) $enrollment->user_id,
                [
                    'ai_requests' => 0, 'ai_failed_requests' => 0,
                    'ai_unanswered_requests' => 0, 'ai_tokens' => 0,
                    'ai_estimated_requests' => 0, 'ai_cost_complete' => true,
                    'ai_measurement_available' => true,
                    'ai_cost_usd' => 0.0, 'ai_cost_egp' => 0.0,
                    'playback_minutes' => 0.0, 'playback_gb_estimated' => 0.0,
                    'allocated_operating_cost_egp' => 0.0,
                    'estimated_operating_cost_egp' => 0.0,
                    'service_cost_actual_egp' => 0.0,
                    'service_cost_with_estimates_egp' => 0.0,
                    'service_cost_complete' => true,
                    'service_cost_estimate_complete' => true,
                ]
            );

            $row = [
                'user_id' => (int) $enrollment->user_id,
                'enrollment_id' => (int) $enrollment->id,
                'search_name' => $enrollment->search_name ?? null,
                'search_email' => $enrollment->email ?? null,
                'is_active' => (bool) $enrollment->active,
                'source' => $source->value,
                'source_label' => $source->reportLabel(),
                'plan_code' => (string) ($snapshot['code'] ?? $enrollment->plan->code ?? ''),
                'plan_name' => (string) ($snapshot['name_ar'] ?? $enrollment->plan->name_ar ?? 'إتاحة قديمة'),
                ...$this->discounts($learnerOrders),
                'total_coins' => (int) $learnerOrders->sum(
                    fn (Order $order): int => (int) data_get(
                        $coinAllocationsByOrder->get((int) $order->id),
                        'total_coins',
                        0
                    )
                ),
                'paid_coins' => (int) $learnerOrders->sum(
                    fn (Order $order): int => (int) data_get(
                        $coinAllocationsByOrder->get((int) $order->id),
                        'paid_coins',
                        0
                    )
                ),
                'reward_coins' => (int) $learnerOrders->sum(
                    fn (Order $order): int => (int) data_get(
                        $coinAllocationsByOrder->get((int) $order->id),
                        'reward_coins',
                        0
                    )
                ),
                'coin_allocation_complete' => $learnerOrders->every(
                    fn (Order $order): bool => (bool) data_get(
                        $coinAllocationsByOrder->get((int) $order->id),
                        'complete',
                        false
                    )
                ),
            ] + $cash + $cost;
            $row['contribution_margin_egp'] = $row['cash_net_complete']
                && $row['service_cost_complete']
                && $row['service_cost_actual_egp'] !== null
                    ? Money::ofEgp($row['cash_net_known_egp'])->sub($row['service_cost_actual_egp'])->toFloat()
                    : null;
            $row['estimated_contribution_margin_egp'] = $row['cash_net_complete']
                && $row['service_cost_with_estimates_egp'] !== null
                    ? Money::ofEgp($row['cash_net_known_egp'])->sub($row['service_cost_with_estimates_egp'])->toFloat()
                    : null;
            if ($detailIds->has($enrollment->user_id)) {
                $row += [
                    'contract_price_coins' => isset($snapshot['price_coins'])
                        ? (int) $snapshot['price_coins']
                        : null,
                    'coupon_codes' => $learnerOrders->pluck('coupon_code')
                        ->filter()
                        ->unique()
                        ->values()
                        ->all(),
                    'access_codes' => $learnerOrders
                        ->map(fn (Order $order): ?string => $order->courseCode?->code)
                        ->filter()
                        ->unique()
                        ->values()
                        ->all(),
                    'orders_count' => $learnerOrders->count(),
                    'purchased_at' => $enrollment->purchased_at,
                ];
                $row += $this->summaries->unitEconomics(
                    $row['cash_net_complete'] ? (float) $row['cash_net_known_egp'] : null,
                    $row['service_cost_actual_egp'],
                    $row['contribution_margin_egp']
                );
            }

            return $row;
        })->values();
    }

    /** Supply the platform collector without building a second course presentation. */
    public function platformFacts(Course $course, ReportPeriod $period, bool $searchNames): array
    {
        $facts = $this->periodFacts($course, $this->enrollmentFacts($course, $searchNames), $period, collect());
        $costs = $facts['costs'];

        return [
            'rows' => $facts['rows'], 'plan_breakdown' => $facts['plans'],
            'cost_warnings' => $costs['unallocated_pools'],
            'service_cost_actual_egp' => ($costs['service_cost_complete'] ?? $costs['complete'])
                ? $costs['service_cost_actual_egp'] : null,
        ];
    }

    private function periodReport(Course $course, Collection $enrollments, ReportPeriod $period, Collection $detailUsers): array
    {
        $facts = $this->periodFacts($course, $enrollments, $period, $detailUsers);
        $rows = $facts['rows'];
        $orders = $facts['orders'];
        $costReport = $facts['costs'];
        $gross = Money::sum($rows->pluck('cash_gross_egp'))->toFloat();
        $estimatedGross = Money::sum($rows->pluck('cash_estimated_gross_egp'))->toFloat();
        $knownNet = Money::sum($rows->pluck('cash_net_known_egp'))->toFloat();
        $pendingGross = Money::sum($rows->pluck('cash_pending_settlement_egp'))->toFloat();
        $cashNetComplete = $rows->every(fn (array $row): bool => (bool) $row['cash_net_complete']);
        $cashGrossComplete = $rows->every(fn (array $row): bool => (bool) $row['cash_gross_complete']);
        $foreignCurrencyExposure = $rows
            ->flatMap(fn (array $row): array => collect($row['cash_foreign_currency_amounts'])
                ->map(fn (float $amount, string $currency): array => [
                    'currency' => $currency,
                    'amount' => $amount,
                ])->values()->all())
            ->groupBy('currency')
            ->map(fn (Collection $items): float => Money::sum($items->pluck('amount'))->toFloat())
            ->all();
        // A directly invoiced course cost is not an invented allocation to its
        // individual students, so the course collector owns this total.
        $serviceCostComplete = (bool) ($costReport['service_cost_complete'] ?? $costReport['complete']);
        $serviceCost = $serviceCostComplete ? $costReport['service_cost_actual_egp'] : null;
        $unitEconomics = $this->summaries->unitEconomics(
            $cashNetComplete ? $knownNet : null,
            $serviceCost,
            $cashNetComplete && $serviceCostComplete
                ? Money::ofEgp($knownNet)->sub($serviceCost)->toFloat()
                : null
        );
        $cashChannels = $rows
            ->flatMap(fn (array $row): array => array_values($row['cash_channels'] ?? []))
            ->groupBy('method')
            ->map(function (Collection $items): array {
                $foreign = $items->flatMap(function (array $item): array {
                    return collect($item['foreign_currency_amounts'] ?? [])
                        ->map(fn (float $amount, string $currency): array => [
                            'currency' => $currency,
                            'amount' => $amount,
                        ])->values()->all();
                })->groupBy('currency')->map(
                    fn (Collection $amounts): float => Money::sum($amounts->pluck('amount'))->toFloat()
                )->all();

                return [
                    'method' => (string) $items->first()['method'],
                    'label' => (string) $items->first()['label'],
                    'paid_coins' => (int) $items->sum('paid_coins'),
                    'gross_egp' => Money::sum($items->pluck('gross_egp'))->toFloat(),
                    'estimated_gross_egp' => Money::sum($items->pluck('estimated_gross_egp'))->toFloat(),
                    'gross_complete' => $items->every(fn (array $item): bool => (bool) $item['gross_complete']),
                    'net_known_egp' => Money::sum($items->pluck('net_known_egp'))->toFloat(),
                    'pending_settlement_egp' => Money::sum($items->pluck('pending_settlement_egp'))->toFloat(),
                    'net_complete' => $items->every(fn (array $item): bool => (bool) $item['net_complete']),
                    'foreign_currency_amounts' => $foreign,
                ];
            })->values();

        return [
            'rows' => $rows,
            'active_students' => $rows->where('is_active', true)->count(),
            'historical_students' => $rows->count(),
            'new_students' => $enrollments->filter(fn (object $enrollment): bool => $period->contains($enrollment->enrolled_at ?: $enrollment->created_at)
            )->count(),
            'grant_students' => $rows->filter(fn (array $row): bool => str_starts_with($row['source'], 'grant'))->count(),
            'code_students' => $rows->filter(fn (array $row): bool => str_contains($row['source'], 'code'))->count(),
            'paid_students' => $rows->where('paid_coins', '>', 0)->count(),
            'coin_allocation_complete' => $rows->every(
                fn (array $row): bool => (bool) $row['coin_allocation_complete']
            ),
            'total_coins' => (int) $rows->sum('total_coins'),
            ...$this->discounts($orders),
            'paid_coins' => (int) $rows->sum('paid_coins'),
            'reward_coins' => (int) $rows->sum('reward_coins'),
            'cash_gross_egp' => $gross,
            'cash_estimated_gross_egp' => $estimatedGross,
            'cash_gross_complete' => $cashGrossComplete,
            'cash_net_known_egp' => $knownNet,
            'cash_pending_settlement_egp' => $pendingGross,
            'cash_net_complete' => $cashNetComplete,
            'cash_foreign_currency_exposure' => $foreignCurrencyExposure,
            'cash_channel_breakdown' => $cashChannels,
            'cash_net_egp' => $cashNetComplete ? $knownNet : null,
            'ai_cost_usd' => $costReport['ai_cost_usd'],
            'ai_requests' => (int) ($costReport['ai_requests'] ?? $rows->sum('ai_requests')),
            'ai_failed_requests' => (int) ($costReport['ai_failed_requests'] ?? $rows->sum('ai_failed_requests')),
            'ai_unanswered_requests' => (int) ($costReport['ai_unanswered_requests'] ?? $rows->sum('ai_unanswered_requests')),
            'ai_tokens' => (int) ($costReport['ai_tokens'] ?? $rows->sum('ai_tokens')),
            'ai_pending_cost_requests' => (int) ($costReport['ai_pending_cost_requests'] ?? $rows->sum('ai_estimated_requests')),
            'ai_estimated_requests' => (int) ($costReport['ai_pending_cost_requests'] ?? $rows->sum('ai_estimated_requests')),
            'ai_cost_complete' => (bool) ($costReport['ai_cost_complete'] ?? $rows->every(fn (array $row): bool => (bool) $row['ai_cost_complete'])),
            'playback_minutes' => $costReport['playback_minutes'],
            'playback_gb_estimated' => $costReport['playback_gb_estimated'],
            'service_cost_complete' => $serviceCostComplete,
            'service_cost_actual_egp' => $serviceCost,
            'service_cost_with_estimates_egp' => $costReport['service_cost_with_estimates_egp'],
            'estimated_contribution_margin_egp' => $cashNetComplete
                && $costReport['service_cost_with_estimates_egp'] !== null
                    ? Money::ofEgp($knownNet)->sub($costReport['service_cost_with_estimates_egp'])->toFloat()
                    : null,
            'contribution_margin_egp' => $cashNetComplete && $serviceCostComplete
                ? Money::ofEgp($knownNet)->sub($serviceCost)->toFloat()
                : null,
            'cost_warnings' => $costReport['unallocated_pools'],
            'service_breakdown' => $costReport['service_breakdown'],
            'plan_breakdown' => $facts['plans'],
        ] + $unitEconomics;
    }

    private function comparisons(array $current, ?array $previous): array
    {
        $metrics = ['new_students', 'paid_coins', 'reward_coins', 'cash_gross_egp',
            'cash_net_egp', 'ai_requests', 'ai_tokens', 'ai_cost_usd',
            'service_cost_actual_egp', 'playback_minutes'];
        $result = [];
        foreach ($metrics as $metric) {
            $value = $current[$metric] ?? null;
            $prior = $previous[$metric] ?? null;
            if ($metric === 'ai_cost_usd') {
                if (! ($current['ai_cost_complete'] ?? false)) {
                    $value = null;
                }
                if (! ($previous['ai_cost_complete'] ?? false)) {
                    $prior = null;
                }
            }
            if ($metric === 'cash_gross_egp') {
                if (! $current['cash_gross_complete'] || ! $current['coin_allocation_complete']) {
                    $value = null;
                }
                if (! ($previous['cash_gross_complete'] ?? false) || ! ($previous['coin_allocation_complete'] ?? false)) {
                    $prior = null;
                }
            }
            if (in_array($metric, ['paid_coins', 'reward_coins', 'cash_net_egp'], true)) {
                if (! $current['coin_allocation_complete']) {
                    $value = null;
                }
                if (! ($previous['coin_allocation_complete'] ?? false)) {
                    $prior = null;
                }
            }
            $result[$metric] = ReportPeriod::compare($value, $prior);
        }

        return $result;
    }

    private function planComparisons(array $current, ?array $previous, bool $hasPrevious): array
    {
        $prior = $previous['period_metrics'] ?? $this->plans->emptyMetrics();
        $comparisons = [];
        foreach ($current['period_metrics'] as $metric => $value) {
            $comparisons[$metric] = ReportPeriod::compare($value, $hasPrevious ? ($prior[$metric] ?? null) : null);
        }

        return $comparisons;
    }
}
