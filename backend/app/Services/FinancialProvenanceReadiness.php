<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\PaymentMethod;
use App\Models\WalletTransaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

final class FinancialProvenanceReadiness
{
    /** @return list<string> */
    public function failures(): array
    {
        $releaseFailures = [];
        if (Schema::hasTable('payment_methods')) {
            $unconfiguredActiveMethods = DB::table('payment_methods')
                ->where('is_active', true)
                ->where(function ($query): void {
                    $query->whereNull('account_details')
                        ->orWhereRaw("TRIM(account_details) = ''")
                        ->orWhere('account_details', PaymentMethod::DEFAULT_ACCOUNT_DETAILS);
                })
                ->count();
            if ($unconfiguredActiveMethods > 0) {
                $releaseFailures[] = "{$unconfiguredActiveMethods} active payment method(s) have no usable account details.";
            }
        }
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

        $required = [
            'wallet_credit_lots',
            'wallet_debit_allocations',
            'financial_entitlement_holds',
        ];
        foreach ($required as $table) {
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
            $missingLots = DB::table('wallet_transactions as wallet_credit')
                ->leftJoin(
                    'wallet_credit_lots as lot',
                    'lot.credit_transaction_id',
                    '=',
                    'wallet_credit.id'
                )
                ->where('wallet_credit.direction', WalletTransaction::DIRECTION_CREDIT)
                ->whereIn('wallet_credit.category', [
                    'package_purchase',
                    'course_service_compensation',
                ])
                ->where('wallet_credit.paid_amount', '>', 0)
                ->whereNull('lot.id')
                ->count();
            if ($missingLots > 0) {
                $failures[] = "{$missingLots} paid wallet credit(s) have no immutable credit lot.";
            }

            $unreconciledReversals = DB::table('orders as orders')
                ->leftJoin('wallet_credit_lots as lot', 'lot.source_order_id', '=', 'orders.id')
                ->whereNotNull('orders.package_id')
                ->where('orders.status', 'approved')
                ->where(function ($query): void {
                    $query->whereNotNull('orders.reversed_at')
                        ->orWhereIn('orders.financial_status', [
                            'refunded',
                            'chargeback',
                            'reversed',
                            'partially_recovered',
                            'review_required',
                        ]);
                })
                ->where(function ($query): void {
                    $query->whereNull('lot.id')->orWhere('lot.status', 'active');
                })
                ->count();
            if ($unreconciledReversals > 0) {
                $failures[] = "{$unreconciledReversals} historical package reversal(s) still require explicit finance reconciliation.";
            }

            $incompleteDebits = DB::query()->fromSub(
                DB::table('wallet_transactions as wt')
                    ->leftJoin('wallet_debit_allocations as allocation', 'allocation.wallet_transaction_id', '=', 'wt.id')
                    ->where('wt.direction', 'debit')
                    ->whereIn('wt.category', ['course_purchase', 'course_chat_upgrade', 'course_full_track_upgrade'])
                    ->where('wt.paid_amount', '>', 0)
                    ->groupBy('wt.id', 'wt.paid_amount')
                    ->havingRaw('COALESCE(SUM(allocation.amount), 0) <> wt.paid_amount')
                    ->select('wt.id'),
                'incomplete_paid_debits'
            )->count();
            if ($incompleteDebits > 0) {
                $failures[] = "{$incompleteDebits} paid wallet debit(s) have incomplete FIFO source allocation.";
            }

            $incompleteOrders = DB::query()->fromSub(
                DB::table('orders as orders')
                    ->leftJoin('wallet_debit_allocations as allocation', 'allocation.course_order_id', '=', 'orders.id')
                    ->whereNotNull('orders.course_id')
                    ->where('orders.payment_method', 'wallet_coins')
                    ->where('orders.status', 'approved')
                    ->where('orders.paid_coins', '>', 0)
                    ->groupBy('orders.id', 'orders.paid_coins')
                    ->havingRaw('COALESCE(SUM(allocation.amount), 0) <> orders.paid_coins')
                    ->select('orders.id'),
                'incomplete_paid_orders'
            )->count();
            if ($incompleteOrders > 0) {
                $failures[] = "{$incompleteOrders} paid course order(s) have incomplete source allocation.";
            }

            $unlinkedPaidOrders = DB::table('orders')
                ->whereNotNull('course_id')
                ->where('payment_method', 'wallet_coins')
                ->where('status', 'approved')
                ->where('paid_coins', '>', 0)
                ->whereNull('wallet_transaction_id')
                ->count();
            if ($unlinkedPaidOrders > 0) {
                $failures[] = "{$unlinkedPaidOrders} paid course order(s) are not linked to their wallet debit.";
            }

            $balanceMismatches = DB::query()->fromSub(
                DB::table('users as users')
                    ->leftJoin('wallet_credit_lots as lot', function ($join): void {
                        $join->on('lot.user_id', '=', 'users.id')
                            ->where('lot.status', '=', 'active');
                    })
                    ->groupBy('users.id', 'users.wallet_purchased_coins')
                    ->havingRaw('COALESCE(SUM(lot.remaining_amount), 0) <> users.wallet_purchased_coins')
                    ->select('users.id'),
                'paid_balance_mismatches'
            )->count();
            if ($balanceMismatches > 0) {
                $failures[] = "{$balanceMismatches} learner paid balance(s) do not match active source lots.";
            }

            $ledgerTailMismatches = DB::table('wallet_transactions as wt')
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
            if ($ledgerTailMismatches > 0) {
                $failures[] = "{$ledgerTailMismatches} wallet ledger tail(s) do not match the learner balance projection.";
            }

            $unledgeredBalances = DB::table('users as users')
                ->leftJoin('wallet_transactions as wt', 'wt.user_id', '=', 'users.id')
                ->whereNull('wt.id')
                ->where(function ($balance): void {
                    $balance->where('users.wallet_coins', '<>', 0)
                        ->orWhere('users.wallet_purchased_coins', '<>', 0)
                        ->orWhere('users.wallet_reward_coins', '<>', 0);
                })
                ->count();
            if ($unledgeredBalances > 0) {
                $failures[] = "{$unledgeredBalances} non-zero learner wallet(s) have no ledger entry.";
            }

            if ($failures !== []) {
                $failures[] = 'Run finance:backfill-provenance --apply and repeat the dry-run audit before release.';
            }

            return $failures;
        } catch (Throwable) {
            return ['Financial provenance audit could not complete; production release is blocked.'];
        }
    }
}
