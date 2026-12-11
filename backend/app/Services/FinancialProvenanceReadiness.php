<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Order;
use App\Models\WalletCreditLot;
use App\Models\WalletTransaction;
use App\Support\FinancialProvenanceSchema;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

final class FinancialProvenanceReadiness
{
    public const PROVENANCE_CREDIT_CATEGORIES = [
        'package_purchase',
        'course_service_compensation',
    ];

    /** @return list<string> */
    public function failures(): array
    {
        $releaseFailures = [];
        foreach (['payment_reconciliation_checkpoints', 'payment_reconciliation_findings'] as $table) {
            if (! Schema::hasTable($table)) {
                $releaseFailures[] = implode(' ', [
                    'Payment provider reconciliation tables are missing.',
                    'Run the current forward migrations before release.',
                ]);

                break;
            }
        }
        if (! Schema::hasTable('financial_anomalies')) {
            $releaseFailures[] = 'Financial anomaly isolation is missing. Run the current forward migrations before release.';
        }

        foreach (FinancialProvenanceSchema::TABLES as $table) {
            if (! Schema::hasTable($table)) {
                return [
                    ...$releaseFailures,
                    'Financial provenance tables are missing. Run migrations and finance:backfill-provenance --apply before release.',
                ];
            }
        }
        if (
            ! Schema::hasTable('orders')
            || ! Schema::hasTable('wallet_transactions')
            || ! Schema::hasTable('users')
        ) {
            return [
                ...$releaseFailures,
                'Financial provenance audit cannot run because core finance tables are missing.',
            ];
        }

        try {
            $failures = $releaseFailures;
            $violations = $this->walletViolations(DB::connection());
            foreach ([
                'missing_lots' => 'paid wallet credit(s) have no immutable credit lot.',
                'unreconciled_reversals' => 'historical package reversal(s) still require explicit finance reconciliation.',
                'incomplete_debits' => 'paid wallet debit(s) have incomplete FIFO source allocation.',
                'incomplete_orders' => 'paid course order(s) have incomplete source allocation.',
                'unlinked_orders' => 'paid course order(s) are not linked to their wallet debit.',
                'balance_mismatches' => 'learner paid balance(s) do not match active source lots.',
                'ledger_tail_mismatches' => 'wallet ledger tail(s) do not match the learner balance projection.',
                'unledgered_balances' => 'non-zero learner wallet(s) have no ledger entry.',
            ] as $check => $description) {
                if ($violations[$check] > 0) {
                    $failures[] = "{$violations[$check]} {$description}";
                }
            }

            if ($failures !== []) {
                $failures[] = 'Run finance:backfill-provenance --apply and repeat the dry-run audit before release.';
            }

            return $failures;
        } catch (Throwable) {
            return ['Financial provenance audit could not complete; production release is blocked.'];
        }
    }

    /** @return array<string,int> */
    public function walletViolations(Connection $connection): array
    {
        $ledgerTailMismatches = $connection->table('wallet_transactions as wt')
            ->join('users as users', 'users.id', '=', 'wt.user_id')
            ->whereNotExists(function ($newer): void {
                $newer->selectRaw('1')
                    ->from('wallet_transactions as newer')
                    ->whereColumn('newer.user_id', 'wt.user_id')
                    ->whereColumn('newer.id', '>', 'wt.id');
            })
            ->where(function ($mismatch): void {
                $mismatch->whereColumn('users.wallet_coins', '<>', 'wt.balance_after')
                    ->orWhereColumn('users.wallet_purchased_coins', '<>', 'wt.paid_balance_after')
                    ->orWhereColumn('users.wallet_reward_coins', '<>', 'wt.reward_balance_after')
                    ->orWhereRaw('wt.balance_after <> wt.paid_balance_after + wt.reward_balance_after');
            })
            ->count();

        $unledgeredBalances = $connection->table('users as users')
            ->leftJoin('wallet_transactions as wt', 'wt.user_id', '=', 'users.id')
            ->whereNull('wt.id')
            ->where(function ($balance): void {
                $balance->where('users.wallet_coins', '<>', 0)
                    ->orWhere('users.wallet_purchased_coins', '<>', 0)
                    ->orWhere('users.wallet_reward_coins', '<>', 0);
            })
            ->count();

        return [
            ...$this->provenanceViolations(connection: $connection),
            'ledger_tail_mismatches' => $ledgerTailMismatches,
            'unledgered_balances' => $unledgeredBalances,
        ];
    }

    /** @return array{missing_lots:int,incomplete_debits:int,incomplete_orders:int,unlinked_orders:int,unreconciled_reversals:int,balance_mismatches:int} */
    public function provenanceViolations(?int $userId = null, ?Connection $connection = null): array
    {
        $connection ??= DB::connection();
        $creditQuery = $connection->table('wallet_transactions as wt')
            ->leftJoin('wallet_credit_lots as lot', 'lot.credit_transaction_id', '=', 'wt.id')
            ->where('wt.direction', WalletTransaction::DIRECTION_CREDIT)
            ->whereIn('wt.category', self::PROVENANCE_CREDIT_CATEGORIES)
            ->where('wt.paid_amount', '>', 0)
            ->whereNull('lot.id')
            ->when($userId, fn ($query) => $query->where('wt.user_id', $userId));

        $debitRows = $connection->table('wallet_transactions as wt')
            ->leftJoin('wallet_debit_allocations as allocation', 'allocation.wallet_transaction_id', '=', 'wt.id')
            ->where('wt.direction', WalletTransaction::DIRECTION_DEBIT)
            ->whereIn('wt.category', WalletTransaction::COURSE_DEBIT_CATEGORIES)
            ->where('wt.paid_amount', '>', 0)
            ->when($userId, fn ($query) => $query->where('wt.user_id', $userId))
            ->groupBy('wt.id', 'wt.paid_amount')
            ->havingRaw('COALESCE(SUM(allocation.amount), 0) <> wt.paid_amount');

        $paidCourseOrders = $connection->table('orders')
            ->whereNotNull('orders.course_id')
            ->where('orders.payment_method', Order::PAYMENT_METHOD_WALLET_COINS)
            ->where('orders.status', Order::STATUS_APPROVED)
            ->where('orders.paid_coins', '>', 0)
            ->when($userId, fn ($query) => $query->where('orders.user_id', $userId));
        $orderRows = (clone $paidCourseOrders)
            ->leftJoin('wallet_debit_allocations as allocation', 'allocation.course_order_id', '=', 'orders.id')
            ->groupBy('orders.id', 'orders.paid_coins')
            ->havingRaw('COALESCE(SUM(allocation.amount), 0) <> orders.paid_coins');

        $balanceRows = $connection->table('users as users')
            ->leftJoin('wallet_credit_lots as lot', function ($join): void {
                $join->on('lot.user_id', '=', 'users.id')
                    ->where('lot.status', '=', WalletCreditLot::STATUS_ACTIVE);
            })
            ->when($userId, fn ($query) => $query->where('users.id', $userId))
            ->groupBy('users.id', 'users.wallet_purchased_coins')
            ->havingRaw('COALESCE(SUM(lot.remaining_amount), 0) <> users.wallet_purchased_coins');

        // Never mutate a historical reversal in a bulk migration. Flag it so
        // finance can reconcile the exact provider event/order deliberately.
        $unreconciledReversals = $connection->table('orders as orders')
            ->leftJoin('wallet_credit_lots as lot', 'lot.source_order_id', '=', 'orders.id')
            ->whereNotNull('orders.package_id')
            ->where('orders.status', Order::STATUS_APPROVED)
            ->where(function ($query): void {
                $query->whereNotNull('orders.reversed_at')
                    ->orWhereIn('orders.financial_status', [
                        ...Order::REVERSED_FINANCIAL_STATUSES,
                        Order::FINANCIAL_REVIEW_REQUIRED,
                    ]);
            })
            ->where(function ($query): void {
                $query->whereNull('lot.id')
                    ->orWhere('lot.status', WalletCreditLot::STATUS_ACTIVE);
            })
            ->when($userId, fn ($query) => $query->where('orders.user_id', $userId))
            ->count();

        return [
            'missing_lots' => $creditQuery->count(),
            'incomplete_debits' => $connection->query()->fromSub($debitRows->select('wt.id'), 'incomplete_paid_debits')->count(),
            'incomplete_orders' => $connection->query()->fromSub($orderRows->select('orders.id'), 'incomplete_paid_orders')->count(),
            'unlinked_orders' => $paidCourseOrders->whereNull('wallet_transaction_id')->count(),
            'unreconciled_reversals' => $unreconciledReversals,
            'balance_mismatches' => $connection->query()->fromSub($balanceRows->select('users.id'), 'paid_balance_mismatches')->count(),
        ];
    }
}
