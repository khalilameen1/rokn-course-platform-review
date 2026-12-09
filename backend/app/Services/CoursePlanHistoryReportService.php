<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Course;
use App\Models\Order;
use App\Support\ReportPeriod;
use Illuminate\Support\Collection;

/** Attributes period activity to its accepted contract, not the learner's current tier. */
final readonly class CoursePlanHistoryReportService
{
    public function __construct(
        private CourseCashAttributionService $cash,
        private CommercialLearnerSummaryService $summaries,
        private AiUsageReportService $usage,
    ) {}

    public function emptyMetrics(): array
    {
        return [
            'students' => 0,
            'paid_coins' => 0,
            'reward_coins' => 0,
            'cash_gross_egp' => 0.0,
            'cash_net_egp' => 0.0,
            'ai_requests' => 0,
            'ai_tokens' => 0,
            'ai_cost_usd' => 0.0,
        ];
    }

    /**
     * Purchase attribution uses the immutable contract, never the current tier.
     * The caller supplies period orders and their already-read ledger evidence.
     * Usage contracts may predate the period, so those are queried separately.
     *
     * @param  Collection<int, Order>  $orders
     * @param  Collection<int|string, covariant non-empty-array<string, mixed>>  $plans
     * @return Collection<int|string, covariant non-empty-array<string, mixed>>
     */
    public function forPeriod(
        Course $course,
        ReportPeriod $period,
        Collection $orders,
        Collection $allocations,
        Collection $coinAllocations,
        Collection $plans,
    ): Collection {
        $plans = collect($plans->all());
        $groups = $orders->groupBy(fn (Order $order): string => trim((string) data_get($order->access_plan_snapshot, 'code')) ?: 'unattributed'
        );
        foreach ($groups as $code => $planOrders) {
            if (! $plans->has($code)) {
                $plans->put($code, $this->summaries->forRows(collect()) + [
                    'plan_code' => $code,
                    'plan_name' => $code === 'unattributed' ? 'فئة تاريخية غير موثقة'
                        : (string) data_get($planOrders->last()->access_plan_snapshot, 'name_ar', $code),
                ]);
            }
        }
        $ai = $this->historicalAiByPlan($course, $period);
        if (! $ai['complete'] && ! $plans->has('unattributed')) {
            $plans->put('unattributed', $this->summaries->forRows(collect()) + [
                'plan_code' => 'unattributed', 'plan_name' => 'فئة تاريخية غير موثقة',
            ]);
        }
        foreach (array_keys($ai['plans']) as $code) {
            if (! $plans->has($code)) {
                $plans->put($code, $this->summaries->forRows(collect()) + [
                    'plan_code' => $code, 'plan_name' => $code,
                ]);
            }
        }
        $unattributedPurchases = $groups->has('unattributed');

        return $plans->map(function (array $plan, string $code) use ($groups, $allocations, $coinAllocations, $ai, $unattributedPurchases): array {
            $planOrders = $groups->get($code, collect());
            $cash = $this->cash->forOrders($planOrders, $allocations, $coinAllocations);
            $metrics = $this->emptyMetrics();
            $metrics['students'] = $planOrders->pluck('user_id')->unique()->count();
            foreach (['paid_coins', 'reward_coins'] as $metric) {
                $metrics[$metric] = (int) $planOrders->sum(fn (Order $order): int => (int) data_get($coinAllocations->get((int) $order->id), $metric, 0)
                );
            }
            $metrics['cash_gross_egp'] = $cash['cash_gross_complete'] ? $cash['cash_gross_egp'] : null;
            $metrics['cash_net_egp'] = $cash['cash_net_complete'] ? $cash['cash_net_known_egp'] : null;
            if (! $planOrders->every(fn (Order $order): bool => (bool) data_get($coinAllocations->get((int) $order->id), 'complete', false))) {
                foreach (['paid_coins', 'reward_coins', 'cash_gross_egp', 'cash_net_egp'] as $metric) {
                    $metrics[$metric] = null;
                }
            }
            foreach (['ai_requests', 'ai_tokens', 'ai_cost_usd'] as $metric) {
                $metrics[$metric] = $ai['complete']
                    ? (isset($ai['plans'][$code]) ? $ai['plans'][$code][$metric] : 0)
                    : null;
            }
            if ($unattributedPurchases) {
                // Missing legacy contracts could belong to any tier: expose the
                // known rows, but do not turn absence of evidence into growth.
                foreach (['students', 'paid_coins', 'reward_coins', 'cash_gross_egp', 'cash_net_egp'] as $metric) {
                    $metrics[$metric] = null;
                }
            }
            $plan['period_metrics'] = $metrics;
            $plan['historical_attribution_complete'] = ! $unattributedPurchases && $ai['complete'];

            return $plan;
        });
    }

    /** Resolve usage against an already accepted contract at the event time. */
    private function historicalAiByPlan(Course $course, ReportPeriod $period): array
    {
        $usage = $this->usage->historicalByPlan($period, (int) $course->id);

        return [
            'complete' => ! $usage->has(''),
            'plans' => $usage->except([''])->map(fn (array $row): array => [
                'ai_requests' => $row['completed_requests'],
                'ai_tokens' => $row['tokens'],
                'ai_cost_usd' => $row['cost_complete'] ? $row['cost_usd'] : null,
            ])->all(),
        ];
    }
}
