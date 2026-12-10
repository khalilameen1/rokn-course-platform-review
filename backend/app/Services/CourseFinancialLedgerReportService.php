<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Course;
use App\Models\CourseCode;
use App\Models\Order;
use App\Models\WalletTransaction;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;

/** Reads course coin spend from the immutable wallet ledger. */
final class CourseFinancialLedgerReportService
{
    private const INCOMPLETE_ALLOCATION = 'wallet_ledger.id IS NULL AND (orders.wallet_transaction_id IS NOT NULL'
        .' OR COALESCE(orders.total_coins, 0) > 0'
        .' OR COALESCE(orders.paid_coins, 0) > 0'
        .' OR COALESCE(orders.reward_coins, 0) > 0)';

    /**
     * @param  Collection<int, Order>  $orders  Persisted staff report orders.
     * @return Collection<int, array{total_coins:int,paid_coins:int,reward_coins:int,complete:bool}>
     */
    public function allocationsForOrders(Collection $orders): Collection
    {
        if ($orders->isEmpty()) {
            return collect();
        }

        $rows = $this->courseOrdersWithLedger()
            ->whereIntegerInRaw('orders.id', $orders->pluck('id'))
            ->select(['orders.id', 'wallet_ledger.amount', 'wallet_ledger.paid_amount', 'wallet_ledger.reward_amount'])
            ->selectRaw('CASE WHEN '.self::INCOMPLETE_ALLOCATION.' THEN 0 ELSE 1 END AS complete')
            ->toBase()
            ->get()
            ->keyBy('id');

        return $orders->mapWithKeys(static function (Order $order) use ($rows): array {
            $allocation = $rows->get((int) $order->id);

            return [(int) $order->id => [
                'total_coins' => (int) ($allocation->amount ?? 0),
                'paid_coins' => (int) ($allocation->paid_amount ?? 0),
                'reward_coins' => (int) ($allocation->reward_amount ?? 0),
                'complete' => (bool) ($allocation->complete ?? true),
            ]];
        });
    }

    /** @param Collection<int, Order> $orders */
    public function attachAllocations(Collection $orders): void
    {
        $allocations = $this->allocationsForOrders($orders);
        foreach ($orders as $order) {
            $allocation = $allocations->get((int) $order->id, [
                'total_coins' => 0,
                'paid_coins' => 0,
                'reward_coins' => 0,
                'complete' => false,
            ]);
            $order->setAttribute('ledger_total_coins', (int) $allocation['total_coins']);
            $order->setAttribute('ledger_paid_coins', (int) $allocation['paid_coins']);
            $order->setAttribute('ledger_reward_coins', (int) $allocation['reward_coins']);
            $order->setAttribute('coin_allocation_complete', (bool) $allocation['complete']);
        }
    }

    /**
     * @param  Collection<int, int>|null  $courseIds
     * @return Collection<int, array{total_buy_count:int,current_period_buy_count:int,total_coins:int,paid_coins:int,reward_coins:int,incomplete_orders:int}>
     */
    public function courseSummaries(
        ?Collection $courseIds = null,
        ?CarbonInterface $periodStart = null,
        ?CarbonInterface $periodEnd = null
    ): Collection {
        $rows = $this->summaryQuery($periodStart, $periodEnd)
            ->when($courseIds !== null, fn ($query) => $query->whereIn('orders.course_id', $courseIds))
            ->addSelect('orders.course_id')
            ->groupBy('orders.course_id')
            ->orderByRaw('MIN(orders.id)')
            ->get();

        return $rows->mapWithKeys(fn (object $row): array => [(int) $row->course_id => [
            'total_buy_count' => (int) $row->total_buy_count,
            'current_period_buy_count' => (int) $row->current_period_buy_count,
            'total_coins' => (int) $row->total_coins,
            'paid_coins' => (int) $row->paid_coins,
            'reward_coins' => (int) $row->reward_coins,
            'incomplete_orders' => (int) $row->incomplete_orders,
        ]]);
    }

    /** @return array{total_coins:int,paid_coins:int,reward_coins:int,incomplete_orders:int} */
    public function activeCourseTotals(): array
    {
        $row = $this->summaryQuery()
            ->whereIn('orders.course_id', Course::query()->select('id'))
            ->first();

        return [
            'total_coins' => (int) $row->total_coins,
            'paid_coins' => (int) $row->paid_coins,
            'reward_coins' => (int) $row->reward_coins,
            'incomplete_orders' => (int) $row->incomplete_orders,
        ];
    }

    /** @return array{count:int,paid_coins:int,reward_coins:int} */
    public function grantUpgradeTotals(): array
    {
        $orders = Order::query()->financiallyEffective()
            ->where(function ($upgrades): void {
                $upgrades->where('notes', 'like', 'Full-track upgrade from grant order #%')
                    ->orWhereHas('parentOrder', function ($parent): void {
                        $parent->whereIn('course_code_id', CourseCode::query()->institutionalGrant()->select('id'));
                    });
            });
        $coins = $this->summaryQuery()->whereIn('orders.id', (clone $orders)->select('id'))->first();

        return [
            'count' => $orders->count(),
            'paid_coins' => (int) $coins->paid_coins,
            'reward_coins' => (int) $coins->reward_coins,
        ];
    }

    /** @return EloquentBuilder<Order> */
    private function courseOrdersWithLedger(): EloquentBuilder
    {
        return Order::query()
            ->whereNotNull('orders.course_id')
            ->whereIn('orders.payment_method', Order::COURSE_SALE_METHODS)
            ->leftJoin('wallet_transactions as wallet_ledger', function ($join): void {
                $join->on('wallet_ledger.id', '=', 'orders.wallet_transaction_id')
                    ->on('wallet_ledger.source_id', '=', 'orders.course_id')
                    ->on('wallet_ledger.user_id', '=', 'orders.user_id')
                    ->where('wallet_ledger.direction', '=', WalletTransaction::DIRECTION_DEBIT)
                    ->whereIn('wallet_ledger.category', WalletTransaction::COURSE_DEBIT_CATEGORIES)
                    ->where('wallet_ledger.source_type', '=', Course::class)
                    ->where('wallet_ledger.amount', '>', 0)
                    ->whereRaw('wallet_ledger.amount = wallet_ledger.paid_amount + wallet_ledger.reward_amount')
                    // One debit cannot fund two live orders. Keep both visible as incomplete.
                    ->whereRaw('NOT EXISTS (SELECT 1 FROM orders AS sibling_orders'
                        .' WHERE sibling_orders.wallet_transaction_id = orders.wallet_transaction_id'
                        .' AND sibling_orders.id <> orders.id'
                        .' AND sibling_orders.deleted_at IS NULL)');
            });
    }

    private function summaryQuery(?CarbonInterface $periodStart = null, ?CarbonInterface $periodEnd = null): Builder
    {
        $countsPeriod = $periodStart !== null && $periodEnd !== null;
        $periodBindings = $countsPeriod
            ? [$this->databaseInstant($periodStart), $this->databaseInstant($periodEnd)]
            : [];

        return $this->courseOrdersWithLedger()
            ->financiallyEffective()
            ->selectRaw('COUNT(*) AS total_buy_count')
            ->selectRaw(
                $countsPeriod
                    ? 'SUM(CASE WHEN orders.approved_at >= ? AND orders.approved_at < ? THEN 1 ELSE 0 END)'
                        .' AS current_period_buy_count'
                    : '0 AS current_period_buy_count',
                $periodBindings
            )
            ->selectRaw('SUM(COALESCE(wallet_ledger.amount, 0)) AS total_coins')
            ->selectRaw('SUM(COALESCE(wallet_ledger.paid_amount, 0)) AS paid_coins')
            ->selectRaw('SUM(COALESCE(wallet_ledger.reward_amount, 0)) AS reward_coins')
            ->selectRaw('SUM(CASE WHEN '.self::INCOMPLETE_ALLOCATION.' THEN 1 ELSE 0 END) AS incomplete_orders')
            ->toBase();
    }

    /** Stored timestamps use the application timezone (see config/app.php). */
    private function databaseInstant(CarbonInterface $instant): string
    {
        return CarbonImmutable::instance($instant)
            ->setTimezone((string) config('app.timezone', 'UTC'))
            ->format('Y-m-d H:i:s');
    }
}
