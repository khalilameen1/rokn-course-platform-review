<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Order;
use App\Models\WalletTransaction;

final class CourseOrderCompensation
{
    public const CATEGORY = 'course_service_compensation';

    public static function eligibleOrder(Order $order): bool
    {
        return (bool) $order->course_id && ! $order->package_id
            && $order->payment_method === Order::PAYMENT_METHOD_WALLET_COINS
            && $order->status === Order::STATUS_APPROVED
            && $order->financial_status === Order::FINANCIAL_SETTLED;
    }

    public static function verifiedDebit(Order $order, bool $lockForUpdate = false): ?WalletTransaction
    {
        $query = $order->walletTransaction();
        if ($lockForUpdate) {
            $query->lockForUpdate();
        }
        $debit = $query->first();
        if (! $debit || $debit->direction !== WalletTransaction::DIRECTION_DEBIT
            || (int) $debit->user_id !== (int) $order->user_id
            || (int) $debit->amount !== (int) $order->total_coins) {
            return null;
        }

        return $debit;
    }

    public static function remainingCoins(Order $order, WalletTransaction $debit): int
    {
        $credited = WalletTransaction::query()
            ->where('user_id', $order->user_id)
            ->where('direction', WalletTransaction::DIRECTION_CREDIT)
            ->where('category', self::CATEGORY)
            ->where('source_type', Order::class)
            ->where('source_id', $order->id)
            ->sum('amount');

        return max(0, (int) $debit->amount - (int) $credited);
    }
}
