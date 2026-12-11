<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Order;
use App\Support\Money;
use App\Support\ReportPeriod;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Financial reporting reads provider charges, never budget reservations. */
final class AiUsageReportService
{
    public function summary(ReportPeriod $period, ?int $courseId = null): array
    {
        return $this->normalize($this->query($period, $courseId)->first());
    }

    public function byUser(ReportPeriod $period, int $courseId, Collection $userIds): Collection
    {
        return $this->query($period, $courseId)->whereIn('user_id', $userIds)
            ->addSelect('user_id')->groupBy('user_id')->get()
            ->mapWithKeys(fn ($row): array => [(int) $row->user_id => $this->normalize($row)]);
    }

    public function byFeature(ReportPeriod $period, int $courseId, Collection $userIds): Collection
    {
        return $this->query($period, $courseId)->whereIn('user_id', $userIds)
            ->addSelect(['user_id', 'feature'])->groupBy('user_id', 'feature')->get()
            ->map(fn ($row): array => ['user_id' => (int) $row->user_id, 'feature' => $row->feature]
                + $this->normalize($row));
    }

    /** Usage recorded against the plan ID for the authoring screen. */
    public function byPlanFeature(ReportPeriod $period, int $courseId): Collection
    {
        return $this->query($period, $courseId)
            ->join('course_access_plans as usage_plan', 'usage_plan.id', '=', 'ai_usage_events.access_plan_id')
            ->addSelect(['usage_plan.code as plan_code', 'ai_usage_events.feature'])
            ->groupBy('usage_plan.code', 'ai_usage_events.feature')->get()
            ->mapWithKeys(fn ($row): array => [$row->plan_code.':'.$row->feature => $this->normalize($row)]);
    }

    /** Historical finance reports use the accepted contract at the time of use. */
    public function historicalByPlan(ReportPeriod $period, int $courseId): Collection
    {
        $contractAtUsage = Order::withTrashed()->select('access_plan_snapshot->code')
            ->whereColumn('orders.course_id', 'ai_usage_events.course_id')
            ->whereColumn('orders.user_id', 'ai_usage_events.user_id')
            ->whereColumn('orders.access_plan_id', 'ai_usage_events.access_plan_id')
            ->whereColumn('orders.approved_at', '<=', 'ai_usage_events.created_at')
            ->whereNotNull('orders.access_plan_snapshot')
            ->orderByDesc('orders.approved_at')->orderByDesc('orders.id')->limit(1);
        $events = $this->window($period, $courseId)->select('ai_usage_events.*')
            ->addSelect(['plan_code' => $contractAtUsage]);

        return $this->aggregate(DB::query()->fromSub($events, 'ai_usage_events'), attributableOnly: true)
            ->selectRaw('TRIM(plan_code) as historical_plan_code')->groupByRaw('TRIM(plan_code)')->get()
            ->mapWithKeys(fn ($row): array => [(string) $row->historical_plan_code => $this->normalize($row)]);
    }

    private function window(ReportPeriod $period, ?int $courseId): Builder
    {
        return $period->apply(DB::table('ai_usage_events'), 'ai_usage_events.created_at')
            ->when($courseId !== null, fn ($query) => $query->where('ai_usage_events.course_id', $courseId));
    }

    private function query(ReportPeriod $period, ?int $courseId): Builder
    {
        return $this->aggregate($this->window($period, $courseId));
    }

    private function aggregate(Builder $query, bool $attributableOnly = false): Builder
    {
        $source = $this->jsonValue('cost_usage_source');
        $delivery = $this->jsonValue('entitlement_delivered');
        $provider = "COALESCE({$source}, '') = 'provider' AND cost_usd IS NOT NULL AND cost_usd >= 0";
        $cached = "COALESCE({$source}, '') = 'cache_zero_cost' AND cost_usd IS NOT NULL AND cost_usd = 0";
        $known = "(({$provider}) OR ({$cached}))";
        $delivered = "status = 'completed' AND COALESCE({$delivery}, 'true') NOT IN ('false', '0')";
        $unanswered = "status = 'completed' AND COALESCE({$delivery}, 'true') IN ('false', '0')";
        $pending = "status = 'completed' AND NOT {$known}";

        return $query->when($attributableOnly, fn (Builder $events) => $events->whereRaw("(status = 'completed' OR ({$provider}))"))
            ->selectRaw("SUM(CASE WHEN {$delivered} THEN 1 ELSE 0 END) as completed_requests")
            ->selectRaw("SUM(CASE WHEN {$unanswered} THEN 1 ELSE 0 END) as unanswered_requests")
            ->selectRaw("SUM(CASE WHEN status IN ('failed', 'cancelled', 'expired') THEN 1 ELSE 0 END) as failed_requests")
            ->selectRaw("SUM(CASE WHEN status = 'completed' THEN total_tokens ELSE 0 END) as tokens")
            ->selectRaw("SUM(CASE WHEN {$provider} THEN 1 ELSE 0 END) as provider_cost_requests")
            ->selectRaw("SUM(CASE WHEN {$pending} THEN 1 ELSE 0 END) as estimated_cost_requests")
            ->selectRaw("SUM(CASE WHEN {$known} THEN cost_usd ELSE 0 END) as cost_usd")
            ->selectRaw("SUM(CASE WHEN {$known} THEN COALESCE(cost_egp, 0) ELSE 0 END) as known_cost_egp")
            ->selectRaw("SUM(CASE WHEN {$known} AND cost_usd > 0 AND cost_egp IS NULL THEN 1 ELSE 0 END) as missing_fx_requests");
    }

    private function normalize(object $row): array
    {
        $pending = (int) $row->estimated_cost_requests;

        return [
            'available' => true,
            'completed_requests' => (int) $row->completed_requests,
            'unanswered_requests' => (int) $row->unanswered_requests,
            'failed_requests' => (int) $row->failed_requests,
            'tokens' => (int) $row->tokens,
            'cost_usd' => round((float) $row->cost_usd, 6),
            'cost_egp' => $pending === 0 && (int) $row->missing_fx_requests === 0
                ? Money::ofEgp($row->known_cost_egp)->toFloat(4) : null,
            'provider_cost_requests' => (int) $row->provider_cost_requests,
            // Kept as a count for existing consumers; no estimated amount is reported.
            'estimated_cost_requests' => $pending,
            'cost_complete' => $pending === 0,
        ];
    }

    private function jsonValue(string $key): string
    {
        return match (DB::connection()->getDriverName()) {
            'mysql', 'mariadb' => "JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.{$key}'))",
            'pgsql' => "metadata->>'{$key}'",
            'sqlite' => "CAST(json_extract(metadata, '$.{$key}') AS TEXT)",
            default => throw new \LogicException('Unsupported reporting database.'),
        };
    }
}
