<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Order;
use App\Support\Money;

final readonly class KashierGatewayEvidenceService
{
    /** Kashier reports the charged amount in EGP; anything beyond sub-piastre noise is a different payment. */
    public const AMOUNT_TOLERANCE_EGP = '0.009';

    private const CAPTURE_OPERATIONS = ['PAY', 'CAPTURE', 'SALE', 'PURCHASE'];

    public function transactionIdConflicts(Order $order, ?string $transactionId): bool
    {
        return $transactionId !== null
            && is_string($order->transaction_id)
            && $order->transaction_id !== ''
            && ! hash_equals($order->transaction_id, $transactionId);
    }

    /** @param array<string, mixed>|null $response */
    public function isCaptured(?array $response): bool
    {
        return $this->isCaptureStatus($this->status($response));
    }

    public function normalizeTransactionId(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $value = trim($value);

        return preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:\/-]{0,190}\z/D', $value) === 1
            ? $value
            : null;
    }

    public function isCaptureStatus(?string $status): bool
    {
        return in_array(strtoupper(trim((string) $status)), ['SUCCESS', 'CAPTURED', 'PAID'], true);
    }

    public const STATUS_KEY = 'rokn_payment_status';

    /** @param array<string,mixed> $evidence @return array<string,mixed> */
    public function withStatusForFiltering(array $evidence): array
    {
        unset($evidence[self::STATUS_KEY]);
        $status = $this->status($evidence);
        if ($status !== null) {
            $evidence[self::STATUS_KEY] = $status;
        }

        return $evidence;
    }

    /** @param array<string,mixed>|null $response */
    public function status(?array $response): ?string
    {
        if (! $response) {
            return null;
        }

        $response = $this->providerPayload($response);
        $reversals = $this->reversalEvents($response);
        if ($reversals !== []) {
            $priority = ['CHARGEBACK' => 4, 'REVERSED' => 3, 'REFUNDED' => 2, 'REFUND' => 1, 'PARTIAL_REFUND' => 1];
            usort($reversals, static fn (array $left, array $right): int => ($priority[$right['payment_status']] ?? 0) <=> ($priority[$left['payment_status']] ?? 0)
            );

            return $reversals[0]['payment_status'];
        }

        $status = $this->reportedStatus($response);

        if ($status === '') {
            foreach (array_reverse($this->financialTransactions($response)) as $transaction) {
                $operation = $this->transactionOperation($transaction);
                if ($operation !== '' && ! in_array($operation, self::CAPTURE_OPERATIONS, true)) {
                    continue;
                }

                $transactionStatus = $this->transactionStatus($transaction);
                if ($operation !== '' && $this->isCaptureStatus($transactionStatus)) {
                    return 'CAPTURED';
                }
                if (preg_match('/\A[A-Z0-9_-]{1,32}\z/D', $transactionStatus) === 1) {
                    return $transactionStatus;
                }
            }
        }

        return $status !== '' && preg_match('/\A[A-Z0-9_-]{1,32}\z/D', $status) === 1
            ? $status
            : null;
    }

    /**
     * @param  array<string,mixed>|null  $response
     * @return array<int,array{payment_status:string,provider_event_id:?string,original_transaction_id:?string,amount:int|float|string|null,currency:?string,occurred_at:?string,evidence_fingerprint:string}>
     */
    public function reversalEvents(?array $response): array
    {
        if (! $response) {
            return [];
        }
        $orderPartiallyRefunded = in_array($this->reportedStatus($response), ['PARTIAL_REFUND', 'PARTIALLY_REFUNDED'], true);
        $events = [];
        foreach ($this->financialTransactions($response) as $transaction) {
            $transactionStatus = $this->transactionStatus($transaction);
            $operation = $this->transactionOperation($transaction);
            if (! in_array($transactionStatus, [
                'SUCCESS', 'CAPTURED', 'PAID', 'REFUND', 'REFUNDED',
                'FULLY_REFUNDED', 'PARTIAL_REFUND', 'PARTIALLY_REFUNDED',
                'CHARGEBACK', 'DISPUTED', 'REVERSED', 'REVERSAL',
            ], true)) {
                continue;
            }

            $paymentStatus = null;
            if (str_contains($operation, 'CHARGEBACK') || str_contains($operation, 'DISPUTE')) {
                $paymentStatus = 'CHARGEBACK';
            } elseif (str_contains($operation, 'REVERS') || str_contains($operation, 'VOID')) {
                $paymentStatus = 'REVERSED';
            } elseif (str_contains($operation, 'REFUND')) {
                $paymentStatus = match (true) {
                    $orderPartiallyRefunded, str_contains($operation, 'PARTIAL'), str_contains($transactionStatus, 'PARTIAL') => 'PARTIAL_REFUND',
                    str_contains($operation, 'FULL') => 'REFUNDED',
                    default => 'REFUND',
                };
            } elseif (in_array($transactionStatus, ['CHARGEBACK', 'DISPUTED'], true)) {
                $paymentStatus = 'CHARGEBACK';
            } elseif (in_array($transactionStatus, ['REVERSED', 'REVERSAL'], true)) {
                $paymentStatus = 'REVERSED';
            } elseif ($transactionStatus === 'FULLY_REFUNDED') {
                $paymentStatus = 'REFUNDED';
            } elseif (in_array($transactionStatus, [
                'REFUND', 'REFUNDED', 'PARTIAL_REFUND', 'PARTIALLY_REFUNDED',
            ], true)) {
                $paymentStatus = in_array($transactionStatus, ['PARTIAL_REFUND', 'PARTIALLY_REFUNDED'], true)
                    ? 'PARTIAL_REFUND'
                    : 'REFUNDED';
            }
            if ($paymentStatus === null) {
                continue;
            }

            $providerEventId = $this->normalizeTransactionId(
                $transaction['eventId'] ?? $transaction['event_id']
                ?? $transaction['refundId'] ?? $transaction['refund_id']
                ?? $transaction['transactionId'] ?? $transaction['transaction_id'] ?? null
            );
            $originalTransactionId = $this->normalizeTransactionId(
                $transaction['originalTransactionId'] ?? $transaction['original_transaction_id']
                ?? $transaction['parentTransactionId'] ?? $transaction['parent_transaction_id'] ?? null
            );
            $amount = $transaction['amount'] ?? $transaction['refundAmount'] ?? null;
            $amount = is_int($amount) || is_float($amount) || is_string($amount) ? $amount : null;
            $currency = strtoupper(trim((string) ($transaction['currency'] ?? $transaction['currencyCode'] ?? '')));
            $currency = preg_match('/\A[A-Z]{3}\z/D', $currency) === 1 ? $currency : null;
            $occurredAt = trim((string) (
                $transaction['createdAt'] ?? $transaction['created_at'] ?? $transaction['date'] ?? ''
            ));
            $occurredAt = $occurredAt !== '' ? $occurredAt : null;
            $fingerprint = hash('sha256', json_encode([
                $paymentStatus, $providerEventId, $originalTransactionId, $amount, $currency, $occurredAt,
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            $events[$providerEventId ?? $fingerprint] = [
                'payment_status' => $paymentStatus,
                'provider_event_id' => $providerEventId,
                'original_transaction_id' => $originalTransactionId,
                'amount' => $amount,
                'currency' => $currency,
                'occurred_at' => $occurredAt,
                'evidence_fingerprint' => $fingerprint,
            ];
        }

        ksort($events);

        return array_values($events);
    }

    public function isPendingStatus(?string $status): bool
    {
        return in_array(strtoupper(trim((string) $status)), [
            'PENDING', 'INITIATED', 'AUTHORIZED', 'PROCESSING',
        ], true);
    }

    private function reportedStatus(array $response): string
    {
        $status = $response['response']['paymentStatus']
            ?? $response['response']['payment_status']
            ?? $response['response']['order']['paymentStatus']
            ?? $response['response']['order']['payment_status']
            ?? $response['response']['data'][0]['paymentStatus']
            ?? $response['response']['data'][0]['payment_status']
            ?? $response['data']['paymentStatus']
            ?? $response['data']['payment_status']
            ?? $response['paymentStatus']
            ?? $response['payment_status']
            ?? null;
        if ($status !== null) {
            return strtoupper(trim((string) $status));
        }

        $envelope = strtoupper(trim((string) (
            $response['response']['status'] ?? $response['data']['status'] ?? $response['status'] ?? ''
        )));

        // When the API includes individual transactions, a successful
        // envelope alone does not distinguish card verification from payment.
        return $envelope === 'SUCCESS' && $this->transactionHistory($response) !== [] ? '' : $envelope;
    }

    /** @param array<string,mixed> $event @param array<string,mixed> $envelope */
    public function refundStatusForOrder(Order $order, array $event, array $envelope): string
    {
        $amount = $this->normalizeAmount($event['amount'] ?? null);
        $reference = $this->paymentIdentity($envelope)['merchant_order_id'];
        $original = $event['original_transaction_id'] ?? null;
        $matchesOrder = $reference !== null
            ? $this->merchantOrderReferenceMatches($order, $reference)
            : $original !== null && $original === $order->transaction_id;

        return $matchesOrder && ($event['currency'] ?? null) === 'EGP'
            && $amount !== null && $amount->isPositive() && $amount->equals($order->final_amount)
            ? 'REFUNDED'
            : 'PARTIAL_REFUND';
    }

    public function mayCaptureWithoutLearner(?string $status): bool
    {
        $status = strtoupper(trim((string) $status));
        if ($status === '') {
            return true;
        }

        return ! in_array($status, [
            'NOT_FOUND', 'UNPAID', 'PENDING', 'INITIATED', 'FAILED', 'FAILURE', 'DECLINED',
            'CANCELLED', 'CANCELED', 'VOIDED', 'EXPIRED',
        ], true);
    }

    public function isFailureStatus(?string $status): bool
    {
        return in_array(strtoupper(trim((string) $status)), [
            'NOT_FOUND', 'UNPAID', 'FAILED', 'FAILURE', 'DECLINED', 'CANCELLED', 'CANCELED',
            'VOIDED', 'EXPIRED',
        ], true);
    }

    /** @param array<string,mixed>|null $response */
    public function transactionId(?array $response): ?string
    {
        if (! $response) {
            return null;
        }

        $direct = $this->normalizeTransactionId(
            $response['response']['transactionId']
            ?? $response['transactionId']
            ?? ($response['data']['transactionId'] ?? null)
        );
        if ($direct !== null) {
            return $direct;
        }

        $successful = array_values(array_filter(
            $this->financialTransactions($response),
            fn (array $transaction): bool => $this->isCaptureStatus($this->transactionStatus($transaction))
        ));
        foreach (array_reverse($successful) as $transaction) {
            if (! in_array($this->transactionOperation($transaction), self::CAPTURE_OPERATIONS, true)) {
                continue;
            }
            $id = $this->normalizeTransactionId(
                $transaction['transactionId'] ?? $transaction['transaction_id'] ?? null
            );
            if ($id !== null) {
                return $id;
            }
        }
        foreach (array_reverse($successful) as $transaction) {
            $id = $this->normalizeTransactionId(
                $transaction['transactionId'] ?? $transaction['transaction_id'] ?? null
            );
            if ($id !== null) {
                return $id;
            }
        }

        return null;
    }

    /** @return list<array<string,mixed>> */
    private function financialTransactions(array $response): array
    {
        // Verifying the cardholder does not authorize or capture the order.
        return array_values(array_filter(
            $this->transactionHistory($response),
            fn (mixed $transaction): bool => is_array($transaction)
                && $this->transactionOperation($transaction) !== '3DSECURE_VERIFY'
        ));
    }

    /** @return array<array-key, mixed> */
    private function transactionHistory(array $response): array
    {
        $transactions = $response['response']['transactions']
            ?? $response['data']['transactions']
            ?? $response['transactions']
            ?? [];

        return is_array($transactions) ? $transactions : [];
    }

    private function transactionStatus(array $transaction): string
    {
        return strtoupper(trim((string) ($transaction['status'] ?? $transaction['paymentStatus'] ?? '')));
    }

    private function transactionOperation(array $transaction): string
    {
        return strtoupper(trim((string) ($transaction['operation'] ?? $transaction['type'] ?? '')));
    }

    public function reversalType(string $paymentStatus): ?string
    {
        return match (strtoupper(trim($paymentStatus))) {
            'REFUND', 'REFUNDED', 'FULLY_REFUNDED',
            'PARTIAL_REFUND', 'PARTIALLY_REFUNDED' => Order::FINANCIAL_REFUNDED,
            'CHARGEBACK', 'DISPUTED' => Order::FINANCIAL_CHARGEBACK,
            'REVERSED', 'REVERSAL' => Order::FINANCIAL_REVERSED,
            default => null,
        };
    }

    /** @param array<string,mixed> $payload @return array<string,mixed> */
    public function sanitize(array $payload): array
    {
        $secretKeys = [
            'signature', 'hash', 'signaturekeys', 'token', 'cardtoken', 'ccvtoken',
            'carddatatoken', 'accesstoken', 'refreshtoken', 'authorization', 'api_key',
            'apikey', 'apipassword', 'password', 'secret', 'secretkey', 'securitycode',
        ];
        $privateContainers = [
            'card', 'cardinfo', 'carddata', 'customer', 'customerdata', 'paymentsource',
            'sourceoffunds', 'requestcredentials', 'credentials', 'auth',
        ];

        foreach ($payload as $key => $value) {
            $keyName = strtolower((string) $key);
            if (in_array($keyName, $secretKeys, true)) {
                unset($payload[$key]);

                continue;
            }
            if (in_array($keyName, $privateContainers, true)) {
                $payload[$key] = '[redacted]';

                continue;
            }
            if (is_array($value)) {
                $payload[$key] = $this->sanitize($value);
            }
        }

        return $payload;
    }

    /** @param array<string,mixed> $response @return array<string,mixed> */
    public function settlementFacts(Order $order, array $response): array
    {
        $payload = $this->providerPayload($response);
        $fee = $this->normalizeAmount($this->firstValue($payload, [
            'fee', 'fees', 'feeAmount', 'fee_amount', 'processingFee', 'response.fee',
            'response.fees', 'response.feeAmount', 'response.settlement.fee', 'data.fee', 'data.feeAmount',
        ]));
        $net = $this->normalizeAmount($this->firstValue($payload, [
            'netAmount', 'net_amount', 'settlementAmount', 'settlement_amount', 'response.netAmount',
            'response.net_amount', 'response.settlement.netAmount', 'response.settlement.amount',
            'data.netAmount', 'data.settlementAmount',
        ]));
        $gross = Money::ofEgp($order->final_amount);
        if ($net === null && $fee !== null) {
            $net = $gross->sub($fee)->max(0);
        }
        $currency = strtoupper((string) ($this->firstValue($payload, [
            'currency', 'response.currency', 'response.settlement.currency', 'data.currency',
        ]) ?? 'EGP'));
        $providerStatus = strtolower(trim((string) ($this->firstValue($payload, [
            'settlementStatus', 'settlement_status', 'response.settlement.status',
            'data.settlementStatus', 'response.paymentStatus', 'response.payment_status',
            'paymentStatus', 'payment_status', 'response.status', 'status',
        ]) ?? 'captured')));

        $facts = [];
        foreach ([
            'gateway_gross_amount' => $gross->toDecimalString(),
            'gateway_currency' => substr($currency, 0, 3),
            'gateway_settlement_status' => $net !== null ? 'settled' : substr($providerStatus, 0, 32),
            'gateway_fee_amount' => $fee?->toDecimalString(),
            'gateway_net_amount' => $net?->toDecimalString(),
            'gateway_settled_at' => $net !== null ? now() : null,
        ] as $field => $value) {
            if ($order->{$field} === null && $value !== null) {
                $facts[$field] = $value;
            }
        }

        return $facts;
    }

    /** @return array{merchant_order_id:mixed,amount:mixed,currency:mixed} */
    public function paymentIdentity(array $response): array
    {
        $payload = $this->providerPayload($response);
        $transaction = $this->financialTransactions($payload)[0] ?? [];

        return [
            'merchant_order_id' => $this->firstValue($payload, [
                'merchantOrderId', 'merchant_order_id', 'order_ref', 'response.merchantOrderId',
                'response.merchant_order_id', 'response.order_ref', 'response.order.merchantOrderId',
                'response.order.merchant_order_id', 'response.order.order_ref',
            ]) ?? $this->firstValue($transaction, ['merchantOrderId'])
                ?? $this->firstValue($payload, ['data.merchantOrderId', 'data.merchant_order_id', 'data.order_ref']),
            'amount' => $this->firstValue($payload, [
                'amount', 'amount.value', 'response.amount', 'response.amount.value',
                'response.paymentAmount', 'response.totalAmount', 'response.order.amount',
                'response.order.amount.value',
            ]) ?? $this->firstValue($transaction, ['amount'])
                ?? $this->firstValue($payload, ['data.amount', 'data.amount.value']),
            'currency' => $this->firstValue($payload, [
                'currency', 'amount.currency', 'response.currency', 'response.amount.currency',
                'response.order.currency',
            ]) ?? $this->firstValue($transaction, ['currency']) ?? $this->firstValue($payload, ['data.currency']),
        ];
    }

    public function merchantOrderReferenceMatches(Order $order, mixed $reportedReference): bool
    {
        return $reportedReference === null
            || hash_equals((string) $order->order_ref, trim((string) $reportedReference));
    }

    /** @param array<string,mixed> $response */
    public function assertMatches(Order $order, array $response): void
    {
        $identity = $this->paymentIdentity($response);
        if (! $this->merchantOrderReferenceMatches($order, $identity['merchant_order_id'])) {
            throw new \RuntimeException('Kashier merchant order reference mismatch.');
        }

        $amount = $identity['amount'];
        $normalizedAmount = $this->normalizeAmount($amount);
        if ($amount === null || $normalizedAmount === null
            || $normalizedAmount->differsFrom(Money::ofEgp($order->final_amount), self::AMOUNT_TOLERANCE_EGP)) {
            throw new \RuntimeException('Kashier payment amount mismatch.');
        }

        $currency = $identity['currency'];
        if ($currency === null || strtoupper(trim((string) $currency)) !== 'EGP') {
            throw new \RuntimeException('Kashier payment currency mismatch.');
        }
    }

    /** @param array<string,mixed> $response @return array<string,mixed> */
    private function providerPayload(array $response): array
    {
        return isset($response['kashier_api_response']) && is_array($response['kashier_api_response'])
            ? $response['kashier_api_response']
            : $response;
    }

    private function firstValue(array $payload, array $paths): mixed
    {
        foreach ($paths as $path) {
            $value = data_get($payload, $path);
            if ($value !== null && $value !== '' && ! is_array($value) && ! is_object($value)) {
                return $value;
            }
        }

        return null;
    }

    /** Provider amounts arrive as numbers or formatted strings ("1,250.00"); keep them exact. */
    private function normalizeAmount(mixed $value): ?Money
    {
        return Money::tryOfEgp($value);
    }
}
