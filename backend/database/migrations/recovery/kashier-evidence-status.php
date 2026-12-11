<?php

declare(strict_types=1);

// Frozen provider-status projection for migration replay. Runtime payment verification and settlement use the application's current contract.
return new class
{
    private const CAPTURE_OPERATIONS = ['PAY', 'CAPTURE', 'SALE', 'PURCHASE'];

    private const STATUS_KEY = 'rokn_payment_status';

    private function normalizeTransactionId(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $value = trim($value);

        return preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:\/-]{0,190}\z/D', $value) === 1
            ? $value
            : null;
    }

    private function isCaptureStatus(?string $status): bool
    {
        return in_array(strtoupper(trim((string) $status)), ['SUCCESS', 'CAPTURED', 'PAID'], true);
    }

    public function withStatusForFiltering(array $evidence): array
    {
        unset($evidence[self::STATUS_KEY]);
        $status = $this->status($evidence);
        if ($status !== null) {
            $evidence[self::STATUS_KEY] = $status;
        }

        return $evidence;
    }

    private function status(?array $response): ?string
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

    private function reversalEvents(?array $response): array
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
            $events[$providerEventId ?? $fingerprint] = ['payment_status' => $paymentStatus];
        }

        ksort($events);

        return array_values($events);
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

    private function financialTransactions(array $response): array
    {
        // Verifying the cardholder does not authorize or capture the order.
        return array_values(array_filter(
            $this->transactionHistory($response),
            fn (mixed $transaction): bool => is_array($transaction)
                && $this->transactionOperation($transaction) !== '3DSECURE_VERIFY'
        ));
    }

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

    private function providerPayload(array $response): array
    {
        return isset($response['kashier_api_response']) && is_array($response['kashier_api_response'])
            ? $response['kashier_api_response']
            : $response;
    }
};
