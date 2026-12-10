<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\OperatingCostPool;
use App\Support\BusinessClock;
use App\Support\Money;
use App\Support\ReportPeriod;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** Recorded final invoices; no inferred bill or allocation by usage. */
final class ProviderInvoiceReportService
{
    private const CONVERTED_SCALE = 8;

    public static function costsComplete(array $invoices, mixed $aiCost): bool
    {
        $costs = $invoices['services']->pluck('actual_egp', 'key');

        return ! $invoices['shared_costs'] && $invoices['missing_fx'] === 0 && $aiCost !== null
            && collect(['bunny_delivery', 'bunny_storage', 'infrastructure'])
                ->every(fn (string $key): bool => $costs->get($key) !== null);
    }

    /** @return Builder<OperatingCostPool> */
    public function finalInvoices(): Builder
    {
        return OperatingCostPool::query()->where('is_final', true);
    }

    public function summary(ReportPeriod $period, ?int $courseId = null): array
    {
        $query = $this->finalInvoices();
        // Recognize a complete invoice at the end of its billing period.
        // Never prorate an invoice into imaginary daily/student charges.
        if ($period->start !== null) {
            $start = BusinessClock::format($period->start, 'Y-m-d');
            $end = BusinessClock::format($period->end, 'Y-m-d');
            $query->where('period_end', $period->contains(BusinessClock::localDate($start)->utc()) ? '>=' : '>', $start)
                ->where('period_end', $period->contains(BusinessClock::localDate($end)->utc()) ? '<=' : '<', $end);
        }
        $sharedCosts = $courseId !== null && (clone $query)->whereNull('course_id')->exists();
        $query->when($courseId !== null, fn ($q) => $q->where('course_id', $courseId));
        $invoices = $this->amountGroups($query, 'service_key');
        $services = collect(OperatingCostPool::SERVICES)->map(function (string $label, string $key) use ($invoices): array {
            $records = $invoices->where('service_key', $key);
            $total = $this->total($records);

            return [
                'key' => $key, 'label' => $label, 'invoices' => (int) $records->sum('count'),
                'actual_egp' => $records->isNotEmpty() && $total['missing_fx'] === 0
                    ? $total['known']->toFloat(self::CONVERTED_SCALE) : null,
                'known_egp' => $total['known']->toFloat(self::CONVERTED_SCALE),
                'missing_fx' => $total['missing_fx'],
            ];
        })->values();

        return [
            'services' => $services,
            'has_invoices' => $invoices->isNotEmpty(),
            'known_total_egp' => $this->total($invoices->whereIn('service_key', array_keys(OperatingCostPool::SERVICES)))['known']->toFloat(self::CONVERTED_SCALE),
            'missing_fx' => (int) $services->sum('missing_fx'),
            'shared_costs' => $sharedCosts,
        ];
    }

    /** @param Builder<OperatingCostPool> $query */
    public function byStatus(Builder $query): array
    {
        $invoices = $this->amountGroups($query, 'is_final');
        $actual = $this->total($invoices->whereStrict('is_final', true));
        $estimated = $this->total($invoices->whereStrict('is_final', false));

        return [
            'actual_egp' => $actual['known']->toFloat(),
            'estimated_egp' => $estimated['known']->toFloat(),
            'missing_fx' => $actual['missing_fx'] + $estimated['missing_fx'],
        ];
    }

    /** @param Builder<OperatingCostPool> $query */
    private function amountGroups(Builder $query, string $dimension): Collection
    {
        // Summing before conversion is exact within one currency and FX rate.
        return (clone $query)->reorder()->select([$dimension, 'currency', 'fx_rate_to_egp'])
            ->selectRaw('COUNT(*) AS invoice_count, SUM(amount) AS amount')
            ->groupBy($dimension, 'currency', 'fx_rate_to_egp')->get()
            ->toBase()->map(fn (OperatingCostPool $invoice): array => [
                $dimension => $invoice->getAttribute($dimension),
                'count' => (int) $invoice->getAttribute('invoice_count'),
                'amount' => $invoice->amountEgp(),
            ]);
    }

    private function total(Collection $groups): array
    {
        return [
            'known' => Money::sum($groups->pluck('amount')),
            'missing_fx' => (int) $groups->whereNull('amount')->sum('count'),
        ];
    }
}
