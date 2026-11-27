<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Order;
use App\Models\PaymentReconciliationCheckpoint;
use App\Models\PaymentReconciliationFinding;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final readonly class KashierReconciliationService
{
    private const PROVIDER = 'kashier';

    public function __construct(
        private KashierOrderSettlementService $settlements,
        private KashierGatewayEvidenceService $evidence,
        private KashierProviderOrderService $providerOrders,
        private OrderLifecycleService $orders
    ) {}

    /**
     * @return array{checked:int,consistent:int,fulfilled:int,reversed:int,findings:int,unavailable:int,wrapped:bool,cursor:int}
     */
    public function reconcile(int $limit, bool $restart = false): array
    {
        $limit = max(1, min(1000, $limit));
        $checkpoint = PaymentReconciliationCheckpoint::query()->firstOrCreate(
            ['provider' => self::PROVIDER],
            ['cursor_order_id' => 0]
        );
        if ($restart) {
            $checkpoint->update(['cursor_order_id' => 0]);
            $checkpoint->refresh();
        }

        // Starting a retry does not change the outcome of the last finished batch.
        $checkpoint->update(['last_started_at' => now()]);

        // Two lanes, both on indexed columns. Pending orders are the ones a
        // late capture can still settle, so the newest of them are checked on
        // every run. The remaining capacity walks a cursor over the bounded
        // window in which a captured order can still be refunded or charged
        // back; history older than that window is no longer polled.
        $pending = $this->pendingBatch(intdiv($limit + 1, 2));
        $floor = $this->windowFloor();
        $cursor = max((int) $checkpoint->cursor_order_id, $floor ?? 0);
        $sweepLimit = $limit - $pending->count();
        $wrapped = false;
        $swept = new Collection;
        if ($floor !== null && $sweepLimit > 0) {
            $swept = $this->batchAfter($cursor, $sweepLimit);
            if ($swept->isEmpty() && $cursor > $floor) {
                $wrapped = true;
                $checkpoint->increment('cycles');
                $cursor = $floor;
                $swept = $this->batchAfter($cursor, $sweepLimit);
            }
        }

        $stats = [
            'checked' => 0,
            'consistent' => 0,
            'fulfilled' => 0,
            'reversed' => 0,
            'findings' => 0,
            'unavailable' => 0,
            'wrapped' => $wrapped,
            'cursor' => $cursor,
        ];

        $inspected = [];
        foreach ([$pending, $swept] as $lane => $orders) {
            foreach ($orders as $order) {
                if (! isset($inspected[$order->id])) {
                    $inspected[$order->id] = true;
                    $this->inspect($order, $stats);
                }
                if ($lane === 1) {
                    $stats['cursor'] = (int) $order->id;
                }
            }
        }

        $errorCode = $stats['checked'] > 0 && $stats['unavailable'] === $stats['checked']
            ? 'provider_unavailable'
            : null;
        $completedAt = now();
        $checkpoint->update([
            'cursor_order_id' => $stats['cursor'],
            'last_batch_size' => $stats['checked'],
            'last_completed_at' => $completedAt,
            'last_error_at' => $errorCode ? $completedAt : null,
            'last_error_code' => $errorCode,
            'metadata' => $stats,
        ]);

        return $stats;
    }

    /** @param array<string, int|bool> $stats */
    private function inspect(Order $order, array &$stats): void
    {
        $stats['checked']++;
        try {
            $outcome = $this->reconcileOrder($order);
            $stats[$outcome]++;
            if (
                $outcome === 'unavailable'
                || (
                    $outcome === 'reversed'
                    && $order->fresh()->financial_status === Order::FINANCIAL_REVIEW_REQUIRED
                )
            ) {
                $stats['findings']++;
            }
        } catch (Throwable $exception) {
            $stats['findings']++;
            $this->recordFinding(
                $order,
                'reconciliation_exception',
                null,
                null,
                ['exception' => $exception::class]
            );
            Log::error('Kashier reconciliation could not inspect an order', [
                'order_id' => $order->id,
                'order_ref' => $order->order_ref,
                'exception' => $exception::class,
            ]);
        }
    }

    /** @return Collection<int, Order> */
    private function pendingBatch(int $limit): Collection
    {
        $hours = max(1, (int) config('operations.kashier_reconcile_pending_window_hours', 72));

        return Order::query()
            ->where('payment_method', Order::PAYMENT_METHOD_KASHIER)
            ->where('status', Order::STATUS_PENDING)
            ->whereNotNull('order_ref')
            ->where('created_at', '>=', now()->subHours($hours))
            ->orderByDesc('id')
            ->limit($limit)
            ->get();
    }

    /** The id just below the oldest order still inside the reversal window. */
    private function windowFloor(): ?int
    {
        $first = Order::query()
            ->where('payment_method', Order::PAYMENT_METHOD_KASHIER)
            ->where('created_at', '>=', $this->windowStart())
            ->min('id');

        return $first === null ? null : (int) $first - 1;
    }

    private function windowStart(): CarbonInterface
    {
        return now()->subDays(max(1, (int) config('operations.kashier_reconcile_window_days', 120)));
    }

    /** @return Collection<int, Order> */
    private function batchAfter(int $cursor, int $limit): Collection
    {
        return Order::query()
            ->where('payment_method', Order::PAYMENT_METHOD_KASHIER)
            ->whereNotNull('order_ref')
            ->where('id', '>', $cursor)
            ->where('created_at', '>=', $this->windowStart())
            ->orderBy('id')
            ->limit($limit)
            ->get();
    }

    /** @return 'consistent'|'fulfilled'|'reversed'|'findings'|'unavailable' */
    private function reconcileOrder(Order $order): string
    {
        $response = $this->providerOrders->fetch((string) $order->order_ref);
        if ($response === null) {
            $this->recordFinding($order, 'provider_unavailable', null, null, []);

            return 'unavailable';
        }

        $providerStatus = $this->evidence->status($response);
        $transactionId = $this->evidence->transactionId($response);
        $evidence = $this->safeEvidence($response, $providerStatus, $transactionId);
        if ($providerStatus === null) {
            $this->recordFinding(
                $order,
                'provider_status_missing',
                null,
                $transactionId,
                $evidence
            );

            return 'findings';
        }

        if ($this->evidence->isCaptured($response)) {
            try {
                $this->evidence->assertMatches($order, $response);
            } catch (Throwable $exception) {
                $this->markForReview($order, 'captured_evidence_mismatch');
                $this->recordFinding(
                    $order,
                    'captured_evidence_mismatch',
                    $providerStatus,
                    $transactionId,
                    $evidence + ['exception' => $exception::class]
                );

                return 'findings';
            }

            if ($this->evidence->transactionIdConflicts($order, $transactionId)) {
                $this->settlements->flagApprovedTransactionConflict($order, $transactionId, $response);
                $this->recordFinding(
                    $order,
                    'captured_transaction_conflict',
                    $providerStatus,
                    $transactionId,
                    $evidence
                );

                return 'findings';
            }

            $reconciled = $this->settlements->fulfillOrder(
                $order,
                $transactionId,
                [
                    'verified_via' => 'scheduled_kashier_reconciliation',
                    'kashier_api_response' => $response,
                ]
            );
            if (
                $reconciled->status !== Order::STATUS_APPROVED
                || $reconciled->financial_status !== Order::FINANCIAL_SETTLED
            ) {
                $this->recordFinding(
                    $reconciled,
                    'captured_local_fulfillment_blocked',
                    $providerStatus,
                    $transactionId,
                    $evidence
                );

                return 'findings';
            }

            $this->resolveOpenFindings($reconciled);

            return $order->status === Order::STATUS_APPROVED ? 'consistent' : 'fulfilled';
        }

        if ($providerStatus === 'NOT_FOUND' && $order->status === Order::STATUS_PENDING) {
            if ($order->financial_status === Order::FINANCIAL_REVIEW_REQUIRED) {
                $this->recordFinding(
                    $order,
                    'provider_missing_local_review_required',
                    $providerStatus,
                    $transactionId,
                    $evidence
                );

                return 'findings';
            }

            // The provider-side order can be absent until the learner opens
            // the HPP. Only local expiry proves that this particular checkout
            // may be closed; otherwise a periodic scan would cancel a fresh
            // link and allow two payable attempts for the same tap.
            if ($order->isCheckoutExpired()) {
                $this->settlements->cancelPendingOrder($order, $evidence);
            }
            $this->resolveOpenFindings($order->fresh());

            return 'consistent';
        }

        if ($providerStatus === 'NOT_FOUND') {
            if (in_array($order->status, [Order::STATUS_CANCELLED, Order::STATUS_REJECTED], true)) {
                $this->resolveOpenFindings($order);

                return 'consistent';
            }

            // Provider retention is not guaranteed to match the application's
            // financial history. Absence is a finding, not evidence that can
            // undo or quarantine an otherwise settled local order.
            $this->recordFinding(
                $order,
                'provider_missing_local_order',
                $providerStatus,
                $transactionId,
                $evidence
            );

            return 'findings';
        }

        $reversalType = $this->evidence->reversalType($providerStatus);
        if ($reversalType !== null) {
            $this->applyReversal($order, $reversalType, $providerStatus, $transactionId, $evidence);

            return 'reversed';
        }

        if ($providerStatus !== 'NOT_FOUND' && $this->evidence->isFailureStatus($providerStatus)) {
            if ($order->status === Order::STATUS_PENDING) {
                $reconciled = $this->settlements->cancelPendingOrder($order, $evidence);
                if ($reconciled->financial_status === Order::FINANCIAL_REVIEW_REQUIRED) {
                    $this->recordFinding(
                        $reconciled,
                        'provider_failed_local_review_required',
                        $providerStatus,
                        $transactionId,
                        $evidence
                    );

                    return 'findings';
                }
                $this->resolveOpenFindings($reconciled);

                return 'consistent';
            }
            if (in_array($order->status, [Order::STATUS_CANCELLED, Order::STATUS_REJECTED], true)) {
                $this->resolveOpenFindings($order);

                return 'consistent';
            }

            $this->markForReview($order, 'provider_failed_local_settled');
            $this->recordFinding(
                $order,
                'provider_failed_local_settled',
                $providerStatus,
                $transactionId,
                $evidence
            );

            return 'findings';
        }

        if ($this->evidence->isPendingStatus($providerStatus)
            && $order->status === Order::STATUS_PENDING) {
            if ($order->financial_status === Order::FINANCIAL_REVIEW_REQUIRED) {
                $this->recordFinding(
                    $order,
                    'provider_pending_local_review_required',
                    $providerStatus,
                    $transactionId,
                    $evidence
                );

                return 'findings';
            }
            if ($order->isCheckoutExpired()) {
                $this->recordFinding(
                    $order,
                    'provider_pending_after_local_expiry',
                    $providerStatus,
                    $transactionId,
                    $evidence
                );

                return 'findings';
            }
            $this->resolveOpenFindings($order);

            return 'consistent';
        }

        $this->markForReview($order, 'provider_local_status_mismatch');
        $this->recordFinding(
            $order,
            'provider_local_status_mismatch',
            $providerStatus,
            $transactionId,
            $evidence
        );

        return 'findings';
    }

    public function confirmReversal(Order $order): bool
    {
        if ($order->payment_method !== Order::PAYMENT_METHOD_KASHIER) {
            return false;
        }

        $response = $this->providerOrders->fetch((string) $order->order_ref);
        $status = $this->evidence->status($response);
        if ($response === null || $status === null || ($type = $this->evidence->reversalType($status)) === null) {
            return false;
        }

        $transactionId = $this->evidence->transactionId($response);
        $evidence = $this->safeEvidence($response, $status, $transactionId);
        if ($evidence['merchant_order_id'] !== null && (string) $evidence['merchant_order_id'] !== $order->order_ref) {
            return false;
        }

        $this->applyReversal($order, $type, $status, $transactionId, $evidence);

        return true;
    }

    /** @param array<string, mixed> $evidence */
    private function applyReversal(
        Order $order,
        string $reversalType,
        string $providerStatus,
        ?string $transactionId,
        array $evidence
    ): void {
        $this->settlements->recordFinancialReversal(
            $order,
            $reversalType,
            $providerStatus,
            $transactionId,
            $evidence
        );
        $reconciled = $order->fresh();
        if ($reconciled->financial_status === Order::FINANCIAL_REVIEW_REQUIRED) {
            $this->recordFinding(
                $reconciled,
                'provider_reversal_requires_review',
                $providerStatus,
                $transactionId,
                $evidence
            );
            Log::warning('Kashier reversal requires financial review', [
                'order_id' => $reconciled->id,
                'order_ref' => $reconciled->order_ref,
                'provider_status' => $providerStatus,
            ]);
        } else {
            $this->resolveOpenFindings($reconciled);
        }
    }

    /** @return array<string, mixed> */
    private function safeEvidence(array $response, ?string $status, ?string $transactionId): array
    {
        return [
            'status' => $status,
            'transaction_id' => $transactionId,
            'merchant_order_id' => $this->firstScalar($response, [
                'response.merchantOrderId',
                'response.order.merchantOrderId',
                'response.transactions.0.merchantOrderId',
                'data.merchantOrderId',
                'merchantOrderId',
            ]),
            'amount' => $this->firstScalar($response, [
                'response.amount',
                'response.amount.value',
                'response.order.amount',
                'response.transactions.0.amount',
                'data.amount',
                'amount',
            ]),
            'currency' => $this->firstScalar($response, [
                'response.currency',
                'response.amount.currency',
                'response.order.currency',
                'response.transactions.0.currency',
                'data.currency',
                'currency',
            ]),
            'reversal_events' => $this->evidence->reversalEvents($response),
        ];
    }

    private function firstScalar(array $payload, array $paths): int|float|string|null
    {
        foreach ($paths as $path) {
            $value = data_get($payload, $path);
            if (is_int($value) || is_float($value) || is_string($value)) {
                return $value;
            }
        }

        return null;
    }

    /** @param array<string, mixed> $evidence */
    private function recordFinding(
        Order $order,
        string $kind,
        ?string $providerStatus,
        ?string $transactionId,
        array $evidence
    ): PaymentReconciliationFinding {
        $fingerprint = hash('sha256', implode('|', [
            self::PROVIDER,
            (string) $order->id,
            $kind,
            (string) $providerStatus,
            (string) $transactionId,
        ]));

        return DB::transaction(function () use (
            $fingerprint,
            $order,
            $kind,
            $providerStatus,
            $transactionId,
            $evidence
        ): PaymentReconciliationFinding {
            // Reconciliation and a dashboard decision can touch the same row
            // at once. Read the review state under the row lock so a provider
            // observation that lands after “resolved” reliably reopens it,
            // rather than saving fresh evidence into a falsely closed item.
            $finding = PaymentReconciliationFinding::query()
                ->where('fingerprint', $fingerprint)
                ->lockForUpdate()
                ->first() ?: new PaymentReconciliationFinding([
                    'fingerprint' => $fingerprint,
                ]);
            $isNew = ! $finding->exists;
            $finding->fill([
                'provider' => self::PROVIDER,
                'order_id' => $order->id,
                'order_ref' => (string) $order->order_ref,
                'kind' => $kind,
                'local_status' => (string) $order->status,
                'local_financial_status' => (string) $order->financial_status,
                'provider_status' => $providerStatus,
                'provider_transaction_id' => $transactionId,
                'attempts' => $isNew ? 1 : ((int) $finding->attempts + 1),
                'first_seen_at' => $isNew ? now() : $finding->first_seen_at,
                'last_seen_at' => now(),
                'evidence' => $evidence,
            ]);
            if ($isNew || $finding->state === PaymentReconciliationFinding::STATE_RESOLVED) {
                $finding->fill([
                    'state' => PaymentReconciliationFinding::STATE_OPEN,
                    'resolved_at' => null,
                    'resolved_by' => null,
                    'resolution_note' => null,
                ]);
            }
            $finding->save();

            return $finding;
        }, 3);
    }

    private function resolveOpenFindings(Order $order): void
    {
        PaymentReconciliationFinding::query()
            ->where('order_id', $order->id)
            ->where('state', PaymentReconciliationFinding::STATE_OPEN)
            ->update([
                'state' => PaymentReconciliationFinding::STATE_RESOLVED,
                'resolved_at' => now(),
                'resolution_note' => 'Cleared by a later provider reconciliation.',
                'updated_at' => now(),
            ]);
    }

    private function markForReview(Order $order, string $reason): void
    {
        $this->orders->flagExternalFinancialReview(
            $order,
            $reason,
            'Kashier reconciliation requires financial review.',
            'kashier:reconcile-review:'.hash('sha256', implode('|', [
                (string) $order->id,
                $reason,
            ])),
            'kashier'
        );
    }
}
