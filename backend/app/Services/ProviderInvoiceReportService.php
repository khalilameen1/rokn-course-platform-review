<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\OperatingCostPool;
use App\Support\BusinessClock;
use App\Support\Money;
use App\Support\ReportPeriod;

/** Recorded final invoices; no inferred bill or allocation by usage. */
final class ProviderInvoiceReportService
{
    public static function costsComplete(array $invoices, mixed $aiCost): bool
    {
        $costs = $invoices['services']->pluck('actual_egp', 'key');

        return ! $invoices['shared_costs'] && $invoices['missing_fx'] === 0 && $aiCost !== null
            && collect(['bunny_delivery', 'bunny_storage', 'infrastructure'])
                ->every(fn (string $key): bool => $costs->get($key) !== null);
    }

    public function summary(ReportPeriod $period, ?int $courseId = null): array
    {
        $query = OperatingCostPool::query()->where('is_final', true);
        // Recognize a complete invoice at the end of its billing period.
        // Never prorate an invoice into imaginary daily/student charges.
        if ($period->start !== null) {
            $start = BusinessClock::format($period->start, 'Y-m-d');
            $end = BusinessClock::format($period->end, 'Y-m-d');
            $query->where('period_end', $period->contains(BusinessClock::localDate($start)->utc()) ? '>=' : '>', $start)
                ->where('period_end', $period->contains(BusinessClock::localDate($end)->utc()) ? '<=' : '<', $end);
        }
        $sharedCosts = $courseId !== null && (clone $query)->whereNull('course_id')->exists();
        // Exact decimal sums are distributive within one currency and FX rate.
        // The model still owns the conversion, including an unknown exchange rate.
        $invoices = $query->when($courseId !== null, fn ($q) => $q->where('course_id', $courseId))
            ->select(['service_key', 'currency', 'fx_rate_to_egp'])
            ->selectRaw('COUNT(*) AS invoice_count, SUM(amount) AS amount')
            ->groupBy('service_key', 'currency', 'fx_rate_to_egp')->get();
        $services = collect(OperatingCostPool::SERVICES)->map(function (string $label, string $key) use ($invoices): array {
            $records = $invoices->where('service_key', $key);
            $amounts = $records->map(fn (OperatingCostPool $invoice): ?Money => $invoice->amountEgp());

            $missing = $records->filter(fn (OperatingCostPool $row, $index): bool => $amounts->get($index) === null);

            return [
                'key' => $key, 'label' => $label, 'invoices' => (int) $records->sum('invoice_count'),
                'actual_egp' => $records->isNotEmpty() && ! $amounts->containsStrict(null)
                    ? Money::sum($amounts)->toFloat(4) : null,
                'known_egp' => Money::sum($amounts->filter(fn ($amount) => $amount !== null))->toFloat(4),
                'missing_fx' => (int) $missing->sum('invoice_count'),
            ];
        })->values();

        return [
            'services' => $services,
            'has_invoices' => $invoices->isNotEmpty(),
            'known_total_egp' => Money::sum($services->pluck('known_egp'))->toFloat(4),
            'missing_fx' => (int) $services->sum('missing_fx'),
            'shared_costs' => $sharedCosts,
        ];
    }
}
