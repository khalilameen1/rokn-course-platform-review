<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Order;
use Illuminate\Database\Eloquent\Builder;

final readonly class PaymentOperationState
{
    private const PROVIDER_METHODS = [
        Order::PAYMENT_METHOD_KASHIER,
        Order::PAYMENT_METHOD_GOOGLE_PLAY,
        Order::PAYMENT_METHOD_APP_STORE,
    ];

    private const FAILURE_STATUSES = [
        'UNPAID', 'FAILED', 'FAILURE', 'DECLINED', 'VOIDED',
    ];

    private const CREATED_STATUSES = ['NOT_FOUND', 'UNPAID', 'INITIATED'];

    /**
     * Provider states that may still settle without another learner action.
     * A local HPP deadline must not hide these attempts from operations.
     */
    private const CAPTURABLE_STATUSES = [
        'AUTHORIZED', 'PROCESSING', 'SUCCESS', 'CAPTURED', 'PAID',
    ];

    public function __construct(private KashierGatewayEvidenceService $gatewayEvidence) {}

    /** Provider checkout attempts that still need operational follow-up. */
    public function openProviderCheckouts(): Builder
    {
        return Order::query()
            ->whereIn('payment_method', self::PROVIDER_METHODS)
            ->whereNotNull('package_id')
            ->where('status', Order::STATUS_PENDING)
            ->where(fn (Builder $open) => $this->whereOperationallyOpen($open));
    }

    public function providerStatus(Order $order): ?string
    {
        $providerStatus = $order->payment_method === Order::PAYMENT_METHOD_KASHIER
            ? ($this->gatewayEvidence->status($order->payment_gateway_response)
                ?? strtoupper(trim((string) ($order->latestPaymentReconciliationFinding?->provider_status ?? ''))))
            : strtoupper(trim((string) ($order->storePurchase?->status ?? '')));

        return $providerStatus !== '' ? $providerStatus : null;
    }

    public function applyFilter(Builder $query, string $state): void
    {
        if ($state === 'paid') {
            $query->financiallyEffective();

            return;
        }
        if ($state === 'expired') {
            $this->whereOperationallyExpired($query);

            return;
        }
        if ($state === 'created') {
            $query->where('status', Order::STATUS_PENDING)
                ->whereIn('payment_method', self::PROVIDER_METHODS)->whereNotNull('package_id')
                ->where(fn (Builder $evidence) => $this->whereKnownProviderStatus($evidence, self::CREATED_STATUSES, true))
                ->where(fn (Builder $open) => $this->whereOperationallyOpen($open));

            return;
        }
        if ($state === 'pending') {
            $query->where('status', Order::STATUS_PENDING)
                ->where(function (Builder $pending): void {
                    $pending->whereNotIn('payment_method', self::PROVIDER_METHODS)
                        ->orWhereNull('package_id')->orWhere(function (Builder $provider): void {
                            $provider->whereNot(fn (Builder $evidence) => $this->whereKnownProviderStatus($evidence, self::CREATED_STATUSES, true))
                                ->where(fn (Builder $open) => $this->whereOperationallyOpen($open));
                        });
                });

            return;
        }
        if ($state === 'failed') {
            $query->where(function (Builder $failed): void {
                $failed->where('status', Order::STATUS_REJECTED)
                    ->orWhere(function (Builder $providerFailure): void {
                        $providerFailure->where('status', Order::STATUS_CANCELLED)
                            ->where(fn (Builder $evidence) => $this->whereFailureEvidence($evidence));
                    });
            });

            return;
        }

        $query->where(function (Builder $closed): void {
            $closed->where(function (Builder $financiallyClosed): void {
                $financiallyClosed->where('status', Order::STATUS_APPROVED)
                    ->where(function (Builder $ineffective): void {
                        $ineffective->whereNull('financial_status')
                            ->orWhere('financial_status', '!=', Order::FINANCIAL_SETTLED)
                            ->orWhereNotNull('reversed_at');
                    });
            })->orWhere(function (Builder $cancelled): void {
                $cancelled->where('status', Order::STATUS_CANCELLED)
                    ->where(fn (Builder $evidence) => $this->whereNoKnownProviderStatus(
                        $evidence,
                        array_merge(['EXPIRED'], self::FAILURE_STATUSES)
                    ));
            });
        });
    }

    private function whereExpiredDeadline(Builder $query): void
    {
        $query->where(function (Builder $dated): void {
            $dated->whereNotNull('checkout_expires_at')
                ->where('checkout_expires_at', '<=', now());
        })->orWhere(function (Builder $legacy): void {
            $legacy->whereNull('checkout_expires_at')
                ->where('payment_method', Order::PAYMENT_METHOD_KASHIER)
                ->where('created_at', '<=', now()->subMinutes(Order::KASHIER_CHECKOUT_TTL_MINUTES));
        });
    }

    private function whereOperationallyExpired(Builder $query): void
    {
        $query->whereIn('payment_method', self::PROVIDER_METHODS)->whereNotNull('package_id')
            ->where(function (Builder $expired): void {
                $expired->where(function (Builder $providerExpired): void {
                    $providerExpired
                        ->whereIn('status', [Order::STATUS_PENDING, Order::STATUS_CANCELLED])
                        ->where(fn (Builder $provider) => $this->whereKnownProviderStatus(
                            $provider,
                            ['EXPIRED']
                        ));
                })->orWhere(function (Builder $localExpiry): void {
                    $localExpiry->where('status', Order::STATUS_PENDING)
                        ->where(fn (Builder $deadline) => $this->whereExpiredDeadline($deadline))
                        ->where(fn (Builder $provider) => $this->whereNoKnownProviderStatus(
                            $provider,
                            self::CAPTURABLE_STATUSES
                        ));
                });
            });
    }

    private function whereOperationallyOpen(Builder $query): void
    {
        $query->where(fn (Builder $provider) => $this->whereNoKnownProviderStatus(
            $provider,
            ['EXPIRED']
        ))->where(function (Builder $open): void {
            $open->whereNot(fn (Builder $deadline) => $this->whereExpiredDeadline($deadline))
                ->orWhere(fn (Builder $provider) => $this->whereKnownProviderStatus(
                    $provider,
                    self::CAPTURABLE_STATUSES
                ));
        });
    }

    private function whereFailureEvidence(Builder $query): void
    {
        $this->whereKnownProviderStatus($query, self::FAILURE_STATUSES);
    }

    /** @param list<string> $statuses */
    private function whereKnownProviderStatus(Builder $query, array $statuses, bool $includeMissing = false): void
    {
        $path = 'payment_gateway_response->'.KashierGatewayEvidenceService::STATUS_KEY;
        $statuses = array_merge($statuses, array_map('strtolower', $statuses));
        $query->where(function (Builder $provider) use ($statuses, $path, $includeMissing): void {
            $provider->where(function (Builder $kashier) use ($statuses, $path, $includeMissing): void {
                $kashier->where('payment_method', Order::PAYMENT_METHOD_KASHIER)
                    ->where(function (Builder $evidence) use ($statuses, $path, $includeMissing): void {
                        $evidence->where(fn (Builder $known) => $known->whereNotNull($path)->whereIn($path, $statuses))
                            ->orWhere(function (Builder $fallback) use ($statuses, $path, $includeMissing): void {
                                $fallback->whereNull($path)->where(function (Builder $finding) use ($statuses, $includeMissing): void {
                                    $finding->whereHas('latestPaymentReconciliationFinding', fn (Builder $row) => $row->whereIn('provider_status', $statuses));
                                    if ($includeMissing) {
                                        $finding->orWhereDoesntHave('latestPaymentReconciliationFinding', fn (Builder $row) => $row->whereNotNull('provider_status')->where('provider_status', '!=', ''));
                                    }
                                });
                            });
                    });
            })->orWhere(function (Builder $other) use ($statuses, $includeMissing): void {
                $other->where('payment_method', '!=', Order::PAYMENT_METHOD_KASHIER)
                    ->where(function (Builder $store) use ($statuses, $includeMissing): void {
                        $store->whereHas('storePurchase', fn (Builder $row) => $row->whereIn('status', $statuses));
                        if ($includeMissing) {
                            $store->orWhereDoesntHave('storePurchase', fn (Builder $row) => $row->whereNotNull('status')->where('status', '!=', ''));
                        }
                    });
            });
        });
    }

    /** @param list<string> $statuses */
    private function whereNoKnownProviderStatus(Builder $query, array $statuses): void
    {
        $query->whereNot(fn (Builder $matched) => $this->whereKnownProviderStatus($matched, $statuses));
    }

    public function classify(Order $order, ?string $providerStatus): string
    {
        if ($order->isFinanciallyEffective()) {
            return 'paid';
        }
        if ($order->status === Order::STATUS_APPROVED) {
            return 'cancelled';
        }
        if (
            $order->requiresProviderVerification()
            && (
                (
                    $order->status === Order::STATUS_PENDING
                    && $order->isCheckoutExpired()
                    && ! (
                        $providerStatus !== null
                        && in_array($providerStatus, self::CAPTURABLE_STATUSES, true)
                    )
                )
                || (
                    in_array($order->status, [Order::STATUS_PENDING, Order::STATUS_CANCELLED], true)
                    && $providerStatus === 'EXPIRED'
                )
            )
        ) {
            return 'expired';
        }
        if ($order->status === Order::STATUS_REJECTED) {
            return 'failed';
        }
        if (
            $order->status === Order::STATUS_CANCELLED
            && in_array($providerStatus, self::FAILURE_STATUSES, true)
        ) {
            return 'failed';
        }
        if ($order->status === Order::STATUS_CANCELLED) {
            return 'cancelled';
        }
        if (
            $order->status === Order::STATUS_PENDING
            && $order->requiresProviderVerification()
            && ($providerStatus === null || in_array($providerStatus, self::CREATED_STATUSES, true))
        ) {
            return 'created';
        }

        return 'pending';
    }
}
