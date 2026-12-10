<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Order;
use App\Support\BusinessClock;
use App\Support\Money;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

final class PaymentChannelReportService
{
    /** Legacy Kashier amounts are EGP. Store receipts can await their currency. */
    private const REPORT_CURRENCY_SQL = "COALESCE(NULLIF(UPPER(TRIM(gateway_currency)), ''), CASE WHEN payment_method = '"
        .Order::PAYMENT_METHOD_KASHIER."' THEN '".Order::CATALOGUE_CURRENCY."' ELSE '".Order::PROVIDER_CURRENCY_PENDING."' END)";

    private const SETTLEMENT_STATUS_SQL = "COALESCE(gateway_settlement_status, '')";

    private const CONFIRMED_GATEWAY_SQL = self::SETTLEMENT_STATUS_SQL.' NOT IN (?, ?)';

    /** @return array<string, string> */
    public function labels(): array
    {
        return [
            Order::PAYMENT_METHOD_KASHIER => 'Kashier — أندرويد مباشر/الويب',
            Order::PAYMENT_METHOD_GOOGLE_PLAY => 'Google Play',
            Order::PAYMENT_METHOD_APP_STORE => 'App Store',
        ];
    }

    /** @return list<string> */
    public function methods(): array
    {
        return array_keys($this->labels());
    }

    /** @param Builder<Order>|null $scope @return Builder<Order> */
    public function cashOrders(?Builder $scope = null): Builder
    {
        $orders = $scope ? clone $scope : Order::query();

        return $orders->whereIn('payment_method', $this->methods())
            ->where(fn (Builder $source) => $source->whereNotNull('package_id')
                ->orWhere(fn (Builder $course) => $course->where('payment_method', Order::PAYMENT_METHOD_KASHIER)
                    ->whereNotNull('course_id')));
    }

    /**
     * @param  Builder<Order>|null  $scope
     * @return array{count:int,egp_amount:float}
     */
    public function pendingCheckoutSummary(?Builder $scope = null): array
    {
        $query = $this->cashOrders($scope)->withoutEagerLoads()->reorder()
            ->where('status', Order::STATUS_PENDING);

        $count = (clone $query)->count();
        $egpAmount = (float) (clone $query)
            ->whereRaw(self::REPORT_CURRENCY_SQL.' = ?', [Order::CATALOGUE_CURRENCY])
            ->sum('final_amount');

        return ['count' => $count, 'egp_amount' => $egpAmount];
    }

    /**
     * @param  Builder<Order>|null  $scope
     * @return array{
     *   rows: Collection<int, array<string, mixed>>,
     *   egp: array<string, float|int>,
     *   has_other_currencies: bool
     * }
     */
    public function summary(
        ?CarbonInterface $from = null,
        ?CarbonInterface $to = null,
        ?Builder $scope = null
    ): array {
        $query = $this->cashOrders($scope)->withoutEagerLoads()->reorder()
            ->financiallyEffective();

        if ($from !== null) {
            $query->where('approved_at', '>=', $from);
        }
        if ($to !== null) {
            $query->where('approved_at', '<=', $to);
        }

        $status = self::SETTLEMENT_STATUS_SQL;
        $confirmed = self::CONFIRMED_GATEWAY_SQL;
        $test = Order::GATEWAY_SETTLEMENT_TEST_PURCHASE;
        $catalog = Order::GATEWAY_SETTLEMENT_CATALOG_ESTIMATE;
        $unconfirmed = Order::GATEWAY_SETTLEMENT_UNCONFIRMED;
        $estimatedGross = "{$status} <> ? AND (gateway_gross_amount IS NULL OR {$status} = ?)";
        $currency = self::REPORT_CURRENCY_SQL;
        $query->selectRaw('payment_method, '.$currency.' as report_currency')
            ->selectRaw("SUM(CASE WHEN {$status} = ? THEN 1 ELSE 0 END) as test_count", [$test])
            ->selectRaw("SUM(CASE WHEN {$status} <> ? THEN 1 ELSE 0 END) as live_count", [$test])
            ->selectRaw("SUM(CASE WHEN {$status} <> ? THEN COALESCE(package_coins, 0) ELSE 0 END) as live_coins", [$test])
            ->selectRaw("SUM(CASE WHEN {$status} = ? THEN COALESCE(package_coins, 0) ELSE 0 END) as test_coins", [$test])
            ->selectRaw("SUM(CASE WHEN {$estimatedGross} THEN COALESCE(final_amount, 0) ELSE 0 END) as catalog_estimated_gross_amount", [$test, $catalog])
            ->selectRaw("SUM(CASE WHEN {$estimatedGross} THEN 1 ELSE 0 END) as catalog_estimated_gross_count", [$test, $catalog])
            ->selectRaw("SUM(CASE WHEN {$confirmed} THEN COALESCE(gateway_net_amount, CASE
                WHEN gateway_gross_amount IS NOT NULL THEN gateway_gross_amount - COALESCE(gateway_fee_amount, 0)
                WHEN {$currency} = ? THEN COALESCE(final_amount, 0) - COALESCE(gateway_fee_amount, 0)
                ELSE 0 END)
                WHEN {$status} = ? AND {$currency} = ? THEN COALESCE(final_amount, 0)
                ELSE 0 END) as estimated_net_amount",
                [...$unconfirmed, Order::CATALOGUE_CURRENCY, $catalog, Order::CATALOGUE_CURRENCY]);

        foreach (['gross', 'fee', 'net'] as $kind) {
            $amount = "gateway_{$kind}_amount";
            $query->selectRaw("SUM(CASE WHEN {$confirmed} THEN COALESCE({$amount}, 0) ELSE 0 END) as confirmed_{$kind}_amount", $unconfirmed)
                ->selectRaw("SUM(CASE WHEN {$confirmed} AND {$amount} IS NOT NULL THEN 1 ELSE 0 END) as confirmed_{$kind}_count", $unconfirmed);
        }
        $aggregates = $query->groupBy('payment_method', 'report_currency')->toBase()->get();

        $rows = collect();
        foreach ($this->labels() as $method => $label) {
            $matching = $aggregates->filter(
                fn (\stdClass $row): bool => $row->payment_method === $method
            );
            if ($matching->isEmpty()) {
                $rows->push($this->row($method, $label, Order::CATALOGUE_CURRENCY, null));

                continue;
            }

            foreach ($matching as $aggregate) {
                $rows->push($this->row(
                    $method,
                    $label,
                    (string) $aggregate->report_currency,
                    $aggregate
                ));
            }
        }

        $egpRows = $rows->where('currency', Order::CATALOGUE_CURRENCY);

        return [
            'rows' => $rows,
            'egp' => [
                'live_count' => (int) $egpRows->sum('live_count'),
                'test_count' => (int) $egpRows->sum('test_count'),
                'live_coins' => (int) $egpRows->sum('live_coins'),
                'gross_amount' => Money::sum($egpRows->pluck('gross_amount'))->toFloat(),
                'confirmed_gross_amount' => Money::sum($egpRows->pluck('confirmed_gross_amount'))->toFloat(),
                'catalog_estimated_gross_amount' => Money::sum($egpRows->pluck('catalog_estimated_gross_amount'))->toFloat(),
                'confirmed_gross_count' => (int) $egpRows->sum('confirmed_gross_count'),
                'catalog_estimated_gross_count' => (int) $egpRows->sum('catalog_estimated_gross_count'),
                'confirmed_fee_amount' => Money::sum($egpRows->pluck('confirmed_fee_amount'))->toFloat(),
                'confirmed_fee_count' => (int) $egpRows->sum('confirmed_fee_count'),
                'confirmed_net_amount' => Money::sum($egpRows->pluck('confirmed_net_amount'))->toFloat(),
                'estimated_net_amount' => Money::sum($egpRows->pluck('estimated_net_amount'))->toFloat(),
                'pending_settlement_count' => (int) $egpRows->sum('pending_settlement_count'),
            ],
            'has_other_currencies' => $rows->contains(
                fn (array $row): bool => $row['currency'] !== Order::CATALOGUE_CURRENCY && ($row['live_count'] + $row['test_count']) > 0
            ),
        ];
    }

    /**
     * One grouped query supplies the dashboard chart and month comparison.
     * Calling summary() once per month scanned the same settled-order range
     * eight times on every dashboard visit.
     *
     * @return Collection<string, float> keyed by YYYY-MM
     */
    public function monthlyEgpGross(
        CarbonInterface $from,
        CarbonInterface $to
    ): Collection {
        $query = $this->cashOrders()
            ->financiallyEffective()
            ->where('approved_at', '>=', $from)
            ->where('approved_at', '<', $to)
            ->whereRaw(self::REPORT_CURRENCY_SQL.' = ?', [Order::CATALOGUE_CURRENCY])
            ->whereNotNull('gateway_gross_amount')
            ->whereRaw(self::CONFIRMED_GATEWAY_SQL, Order::GATEWAY_SETTLEMENT_UNCONFIRMED);
        // Bind Cairo month boundaries as UTC instants. This also works on
        // MySQL installations without named-zone tables and across DST changes.
        $month = $from->toImmutable()->setTimezone(BusinessClock::timezoneName())->startOfMonth();
        $branches = [];
        $bindings = [];
        while ($month->lt($to)) {
            $next = $month->addMonthNoOverflow()->startOfMonth();
            $branches[] = 'WHEN approved_at < ? THEN ?';
            array_push($bindings, $next->utc()->toDateTimeString(), $month->format('Y-m'));
            $month = $next;
        }
        if ($branches === []) {
            return collect();
        }

        return $query->selectRaw('CASE '.implode(' ', $branches).' END AS report_month', $bindings)
            ->selectRaw('SUM(gateway_gross_amount) AS gross')->groupBy('report_month')
            ->orderBy('report_month')->pluck('gross', 'report_month')
            ->map(fn ($total): float => Money::ofEgp($total)->toFloat());
    }

    /** @return array<string, mixed> */
    private function row(
        string $method,
        string $label,
        string $currency,
        ?\stdClass $aggregate
    ): array {
        return [
            'method' => $method,
            'label' => $label,
            'currency' => $currency,
            'live_count' => (int) ($aggregate->live_count ?? 0),
            'test_count' => (int) ($aggregate->test_count ?? 0),
            'live_coins' => (int) ($aggregate->live_coins ?? 0),
            'test_coins' => (int) ($aggregate->test_coins ?? 0),
            'gross_amount' => Money::ofEgp($aggregate->confirmed_gross_amount ?? 0)
                ->add($currency === Order::CATALOGUE_CURRENCY ? ($aggregate->catalog_estimated_gross_amount ?? 0) : 0)->toFloat(),
            'confirmed_gross_amount' => (float) ($aggregate->confirmed_gross_amount ?? 0),
            'catalog_estimated_gross_amount' => (float) ($aggregate->catalog_estimated_gross_amount ?? 0),
            'confirmed_gross_count' => (int) ($aggregate->confirmed_gross_count ?? 0),
            'catalog_estimated_gross_count' => (int) ($aggregate->catalog_estimated_gross_count ?? 0),
            'confirmed_fee_amount' => (float) ($aggregate->confirmed_fee_amount ?? 0),
            'confirmed_fee_count' => (int) ($aggregate->confirmed_fee_count ?? 0),
            'confirmed_net_amount' => (float) ($aggregate->confirmed_net_amount ?? 0),
            'confirmed_net_count' => (int) ($aggregate->confirmed_net_count ?? 0),
            'pending_settlement_count' => (int) ($aggregate->live_count ?? 0) - (int) ($aggregate->confirmed_net_count ?? 0),
            'estimated_net_amount' => (float) ($aggregate->estimated_net_amount ?? 0),
        ];
    }
}
