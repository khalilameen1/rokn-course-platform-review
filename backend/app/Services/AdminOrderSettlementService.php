<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\SettlementRefusal;

use App\Exceptions\SettlementRejected;

use App\Models\Order;
use App\Support\BusinessClock;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

final class AdminOrderSettlementService
{
    public const MAX_AMOUNT = 9999999999.99;
    public const MIN_GROSS = 0.01;
    public const MIN_REFERENCE_LENGTH = 3;
    public const MAX_REFERENCE_LENGTH = 191;
    public const CURRENCY_PATTERN = '/^[A-Za-z]{3}$/';

    /** A statement may disagree with the captured gross by rounding slack only. */
    public const SETTLEMENT_TOLERANCE_EGP = '0.02';

    /** @param array<string, mixed> $input */
    public function record(Order $order, array $input, int $actorId): void
    {
        $this->assertRecordable($order);

        $gross = Money::ofEgp($input['gross_amount'])->toScale();
        $fee = Money::ofEgp($input['fee_amount'])->toScale();
        $net = Money::ofEgp($input['net_amount'])->toScale();
        $currency = strtoupper((string) $input['currency']);
        $settledAt = BusinessClock::localInputToUtc((string) $input['settled_at']);
        if ($settledAt === null || $settledAt->isAfter(BusinessClock::utcNow()->addMinute())) {
            throw new SettlementRejected(SettlementRefusal::FutureDate);
        }
        if ($gross->sub($fee)->differsFrom($net, self::SETTLEMENT_TOLERANCE_EGP)) {
            throw new SettlementRejected(SettlementRefusal::NetMismatch);
        }
        DB::transaction(function () use ($order, $input, $actorId, $gross, $fee, $net, $currency, $settledAt): void {
            /** @var Order $locked */
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
            $this->assertRecordable($locked);
            if (
                $locked->gateway_gross_amount !== null
                && Money::ofEgp($locked->gateway_gross_amount)->differsFrom($gross, self::SETTLEMENT_TOLERANCE_EGP)
            ) {
                throw new SettlementRejected(SettlementRefusal::GrossMismatch);
            }
            if (filled($locked->gateway_currency) && strtoupper((string) $locked->gateway_currency) !== $currency) {
                throw new SettlementRejected(SettlementRefusal::CurrencyMismatch);
            }

            $response = is_array($locked->payment_gateway_response)
                ? $locked->payment_gateway_response
                : [];
            $response['settlement'] = [
                'source' => 'dashboard_statement',
                'provider_reference' => trim((string) $input['provider_reference']),
                'recorded_by' => $actorId,
                'recorded_at' => now()->toIso8601String(),
            ];
            $locked->forceFill([
                'gateway_gross_amount' => $locked->gateway_gross_amount ?? $gross->toDecimalString(),
                'gateway_fee_amount' => $fee->toDecimalString(),
                'gateway_net_amount' => $net->toDecimalString(),
                'gateway_currency' => $currency,
                'gateway_settlement_status' => 'settled',
                'gateway_settled_at' => $settledAt,
                'payment_gateway_response' => $response,
            ])->save();
        }, 3);
    }

    public static function refusalFor(Order $order): ?SettlementRefusal
    {
        if (
            ! in_array($order->payment_method, [
                Order::PAYMENT_METHOD_KASHIER,
                Order::PAYMENT_METHOD_GOOGLE_PLAY,
                Order::PAYMENT_METHOD_APP_STORE,
            ], true)
            || ($order->package_id === null && ! $order->isDirectCoursePayment())
            || ! $order->isFinanciallyEffective()
        ) {
            return SettlementRefusal::IneligibleOrder;
        }
        if ($order->gateway_settlement_status === 'test_purchase') {
            return SettlementRefusal::TestPurchase;
        }
        if ($order->gateway_net_amount !== null) {
            return SettlementRefusal::AlreadySettled;
        }

        return null;
    }

    private function assertRecordable(Order $order): void
    {
        $reason = self::refusalFor($order);
        if ($reason !== null) {
            throw new SettlementRejected($reason);
        }
    }
}
