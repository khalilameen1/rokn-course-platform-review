<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Order;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;

final readonly class KashierCheckoutFlowService
{
    public function __construct(
        private KashierOrderSettlementService $settlements,
        private KashierGatewayEvidenceService $evidence,
        private KashierProviderOrderService $providerOrders,
        private PaymentApiResponseService $responses
    ) {}

    public function status(
        string $orderRef,
        bool $reconcile = false,
        ?User $user = null
    ): JsonResponse {
        /** @var User $user */
        $user ??= auth('api')->user();
        $order = Order::byOrderRef($orderRef)
            ->where('user_id', $user->id)
            ->with('package')
            ->first();

        if (! $order) {
            Log::info('Kashier status poll: order not found', [
                'order_ref' => $orderRef,
                'user_id' => $user->id,
            ]);

            return $this->responses->make(
                false,
                'عملية الدفع غير متاحة',
                [],
                404,
                'order_not_found'
            );
        }

        if ($reconcile && $order->status === Order::STATUS_PENDING) {
            $order = $this->reconcileProviderOrder($order);
        }
        Log::info('Kashier status poll', [
            'order_ref' => $orderRef,
            'order_id' => $order->id,
            'user_id' => $user->id,
            'status' => $order->status,
            'reconciliation_requested' => $reconcile,
        ]);

        return $this->responses->make(true, 'تم تحميل حالة الدفع', [
            'order_ref' => $order->order_ref,
            'status' => $order->status,
            'checkout_state' => $this->checkoutState($order),
            'financial_status' => $order->financial_status,
            'reversed_at' => $order->reversed_at?->toIso8601String(),
            'transaction_id' => $order->transaction_id,
            'amount' => $order->final_amount,
            'checkout_expires_at' => $order->checkout_expires_at?->toIso8601String(),
            'package' => $order->package ? [
                'id' => $order->package->id,
                'name_ar' => $order->package->name_ar,
                'name_en' => $order->package->name_en,
                'coins' => $order->packageCoinAmount(),
            ] : null,
            'approved_at' => $order->approved_at,
        ]);
    }

    public function abandon(string $orderRef, ?User $user = null): JsonResponse
    {
        /** @var User $user */
        $user ??= auth('api')->user();
        $order = Order::byOrderRef($orderRef)
            ->where('user_id', $user->id)
            ->with('package')
            ->first();

        if (! $order) {
            return $this->responses->make(
                false,
                'عملية الدفع غير متاحة',
                [],
                404,
                'order_not_found'
            );
        }

        if ($order->status !== Order::STATUS_PENDING) {
            return $this->responses->make(true, 'تم تحميل حالة الدفع', [
                'order_ref' => (string) $order->order_ref,
                'status' => (string) $order->status,
                'financial_status' => (string) $order->financial_status,
                'coins_added' => $order->isFinanciallyEffective()
                    ? $order->packageCoinAmount()
                    : 0,
            ]);
        }

        // Closing a browser surface is not payment evidence. Ask Kashier
        // before releasing the local intent so a capture racing with the
        // learner's back gesture is never lost or turned into a second debit.
        $provider = $this->providerOrders->fetch((string) $order->order_ref);
        $runtimeState = null;
        if ($this->evidence->isCaptured($provider)) {
            $order = $this->settlements->fulfillOrder(
                $order,
                $this->evidence->transactionId($provider),
                [
                    'verified_via' => 'kashier_api_checkout_abandon',
                    'kashier_api_response' => $provider,
                ]
            );
        } elseif ($provider !== null) {
            $providerStatus = $this->evidence->status($provider);
            if ($reversalType = $this->evidence->reversalType((string) $providerStatus)) {
                if (! $this->settlements->recordFinancialReversal(
                    $order,
                    $reversalType,
                    (string) $providerStatus,
                    $this->evidence->transactionId($provider),
                    $provider
                )) {
                    $runtimeState = 'pending_provider';
                }
            } elseif (! $this->evidence->mayCaptureWithoutLearner($providerStatus)) {
                $order = $this->settlements->cancelPendingOrder($order, [
                    'verified_via' => 'kashier_api_checkout_abandon',
                    'provider_status' => $providerStatus,
                    'kashier_api_response' => $provider,
                ]);
            } else {
                $runtimeState = 'pending_provider';
            }
        } else {
            $runtimeState = 'pending_provider';
        }

        $order = $order->fresh(['package']);
        if ($order->status === Order::STATUS_PENDING && $runtimeState !== null) {
            $order = $this->withCheckoutState($order, $runtimeState);
        }

        return $this->responses->make(true, 'تم تحميل حالة الدفع', [
            'order_ref' => (string) $order->order_ref,
            'status' => (string) $order->status,
            'checkout_state' => $this->checkoutState($order),
            'financial_status' => (string) $order->financial_status,
            'coins_added' => $order->isFinanciallyEffective()
                ? $order->packageCoinAmount()
                : 0,
        ]);
    }

    private function reconcileProviderOrder(
        Order $order
    ): Order {
        $apiResponse = $this->providerOrders->fetch((string) $order->order_ref);
        if ($this->evidence->isCaptured($apiResponse)) {
            try {
                return $this->settlements->fulfillOrder(
                    $order,
                    $this->evidence->transactionId($apiResponse),
                    [
                        'verified_via' => 'kashier_api_status_poll',
                        'kashier_api_response' => $apiResponse,
                    ]
                );
            } catch (\Throwable $exception) {
                Log::error('Kashier status reconciliation failed', [
                    'order_ref' => $order->order_ref,
                    'order_id' => $order->id,
                    'user_id' => $order->user_id,
                    'exception' => $exception::class,
                    'error_fingerprint' => hash('sha256', $exception->getMessage()),
                ]);

                return $this->withCheckoutState($order->fresh(['package']), 'pending_provider');
            }
        }

        $providerStatus = $this->evidence->status($apiResponse);
        if ($reversalType = $this->evidence->reversalType((string) $providerStatus)) {
            $confirmed = $this->settlements->recordFinancialReversal(
                $order,
                $reversalType,
                (string) $providerStatus,
                $this->evidence->transactionId($apiResponse),
                $apiResponse ?? []
            );
            $fresh = $order->fresh(['package']);

            return $confirmed ? $fresh : $this->withCheckoutState($fresh, 'pending_provider');
        }
        if ($order->isCheckoutExpired() && $apiResponse === null) {
            // The local checkout window is the ownership lease for an HPP
            // intent. Once it expires, a provider outage must not turn that
            // lease into a permanent account-wide checkout lock. A later
            // authenticated capture can still settle this cancelled row
            // exactly once through fulfillOrder().
            return $this->settlements->cancelPendingOrder($order, [
                'verified_via' => 'local_checkout_expiry',
                'provider_lookup' => 'unavailable',
            ]);
        }
        if (
            $providerStatus === 'NOT_FOUND'
            && ! $order->isCheckoutExpired()
        ) {
            // Kashier may not create its order until the hosted page is
            // opened. Absence during an active local checkout is therefore
            // not payment failure and must not release a second payable
            // attempt. Expiry or an explicit abandon remains authoritative.
            return $this->withCheckoutState($order->fresh(['package']), 'checkout_opened');
        }
        if ($this->evidence->isFailureStatus($providerStatus)) {
            return $this->settlements->cancelPendingOrder($order, $apiResponse);
        }

        if (
            $order->isCheckoutExpired()
            && ! $this->evidence->mayCaptureWithoutLearner($providerStatus)
        ) {
            // Local expiry only releases an old intent after Kashier proves it
            // is not authorized/processing. This keeps a stale PENDING link
            // from blocking a retry without opening two chargeable attempts.
            return $this->settlements->cancelPendingOrder($order, $apiResponse);
        }

        return $this->withCheckoutState(
            $order->fresh(['package']),
            $this->evidence->mayCaptureWithoutLearner($providerStatus)
                ? 'pending_provider'
                : 'checkout_opened'
        );
    }

    private function checkoutState(Order $order): string
    {
        if ($order->isFinanciallyEffective()) {
            return 'paid';
        }
        if (in_array($order->status, [Order::STATUS_CANCELLED, Order::STATUS_REJECTED], true)) {
            return 'cancelled';
        }
        if (
            $order->status === Order::STATUS_PENDING
            && $order->getAttribute('checkout_runtime_state')
        ) {
            return (string) $order->getAttribute('checkout_runtime_state');
        }
        if ($order->isCheckoutExpired()) {
            return 'expired';
        }

        return $order->status === Order::STATUS_PENDING
            ? 'checkout_opened'
            : 'cancelled';
    }

    private function withCheckoutState(Order $order, string $state): Order
    {
        $order->setAttribute('checkout_runtime_state', $state);

        return $order;
    }
}
