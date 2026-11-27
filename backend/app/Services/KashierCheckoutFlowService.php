<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\KashierCheckoutConflict;
use App\Models\Order;
use App\Models\Package;
use App\Models\User;
use App\Support\Money;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

final readonly class KashierCheckoutFlowService
{
    public function __construct(
        private KashierService $kashier,
        private KashierOrderSettlementService $settlements,
        private KashierGatewayEvidenceService $evidence,
        private KashierProviderOrderService $providerOrders,
        private KashierCheckoutOrderService $checkoutOrders,
        private CourseCheckoutService $courseCheckouts,
        private PaymentApiResponseService $responses,
        private KashierConfigurationService $configuration
    ) {}

    public function initiate(
        Request $request,
        bool $allowPendingRecovery = true,
        ?User $user = null,
        ?string $callbackUrl = null
    ): JsonResponse {
        $bodyHasKey = array_key_exists('idempotency_key', $request->all());
        $headerHasKey = $request->hasHeader('Idempotency-Key');
        $bodyKey = $bodyHasKey ? $request->input('idempotency_key') : null;
        $headerKey = $headerHasKey ? $request->header('Idempotency-Key') : null;

        if (
            $bodyHasKey
            && $headerHasKey
            && (
                ! is_string($bodyKey)
                || ! is_string($headerKey)
                || ! hash_equals($bodyKey, $headerKey)
            )
        ) {
            return $this->responses->make(
                false,
                "تغيّر طلب الدفع أثناء التنفيذ\nأعد المحاولة",
                [],
                422,
                'checkout_idempotency_mismatch',
                [
                    'idempotency_key' => [
                        'أعد محاولة الدفع',
                    ],
                ]
            );
        }

        if (! $bodyHasKey && $headerHasKey) {
            $request->merge(['idempotency_key' => $headerKey]);
        }

        try {
            $validated = $request->validate([
                'package_id' => 'required|integer|exists:packages,id',
                'expected_amount' => 'nullable|numeric|min:0.01|max:100000000',
                'expected_coins' => 'nullable|integer|min:1|max:1000000000',
                'course_checkout_id' => 'nullable|uuid',
                'checkout_surface' => 'nullable|in:browser',
                'idempotency_key' => [
                    'nullable',
                    'string',
                    'min:16',
                    'max:140',
                    'regex:/\A[A-Za-z0-9][A-Za-z0-9._:-]{15,139}\z/D',
                ],
            ]);
            if (($validated['checkout_surface'] ?? null) === 'browser' && empty($validated['course_checkout_id'])) {
                throw ValidationException::withMessages(['course_checkout_id' => 'اختر الاشتراك قبل الدفع']);
            }
        } catch (ValidationException $exception) {
            return $this->responses->make(
                false,
                'راجع بيانات الدفع',
                [],
                422,
                'validation_error',
                $exception->errors()
            );
        }

        /** @var User $user */
        $user ??= auth('api')->user();
        $callbackUrl ??= route('payment.callback');
        $browserCheckoutId = ($validated['checkout_surface'] ?? null) === 'browser'
            ? (string) $validated['course_checkout_id'] : null;
        $package = Package::findOrFail($request->package_id);

        try {
            $this->configuration->get();
        } catch (\RuntimeException $exception) {
            Log::critical('Kashier payment initiation blocked by configuration', [
                'exception' => $exception::class,
            ]);

            return $this->responses->make(
                false,
                "الدفع غير متاح الآن\nحاول لاحقًا",
                [],
                503,
                'payment_configuration_unavailable'
            );
        }

        Log::info('Kashier payment initiation started', [
            'user_id' => $user->id,
            'package_id' => $package->id,
            'amount' => $package->price,
        ]);

        $clientRequestKey = (string) ($validated['idempotency_key'] ?? '');
        $orderRef = null;
        try {
            $checkout = DB::transaction(function () use ($user, $package, $clientRequestKey, $validated): array {
                $checkout = $this->checkoutOrders->beginCheckout(
                    $user,
                    $package,
                    $clientRequestKey,
                    isset($validated['expected_amount']) ? Money::ofEgp($validated['expected_amount']) : null,
                    isset($validated['expected_coins']) ? (int) $validated['expected_coins'] : null,
                    $validated['course_checkout_id'] ?? null
                );
                if ($checkout['closed'] === null && ! empty($validated['course_checkout_id'])) {
                    // Bind before returning any payment URL. A rejected binding
                    // rolls back the local order and cannot leave a phantom payment.
                    app(CourseCheckoutService::class)->bindFundingOrder(
                        $user,
                        (string) $validated['course_checkout_id'],
                        $checkout['order']
                    );
                }

                return $checkout;
            }, 3);

            /** @var Order $order */
            $order = $checkout['order'];
            $orderRef = (string) $order->order_ref;

            if ($checkout['closed'] !== null) {
                if ($checkout['closed'] === 'expired' && $order->status === Order::STATUS_PENDING) {
                    $order = $this->reconcileProviderOrder($order);
                    if ($order->status === Order::STATUS_PENDING) {
                        return $this->pendingCheckoutResponse($order, $callbackUrl, $browserCheckoutId);
                    }
                }
                if ($order->isFinanciallyEffective()) {
                    return $this->completedCheckoutResponse($order);
                }
                $expired = $checkout['closed'] === 'expired'
                    && $order->status !== Order::STATUS_APPROVED;

                return $this->responses->make(
                    false,
                    $expired
                        ? "انتهت محاولة الدفع\nابدأ محاولة جديدة"
                        : "أغلقت محاولة الدفع\nابدأ محاولة جديدة",
                    [
                        'order_ref' => $orderRef,
                        'status' => $order->status,
                    ],
                    409,
                    $expired ? 'checkout_attempt_expired' : 'checkout_attempt_closed'
                );
            }

            Log::info('Kashier order created', [
                'order_ref' => $orderRef,
                'order_id' => $order->id,
                'user_id' => $user->id,
                'package_id' => $package->id,
                'amount' => $order->final_amount,
                'is_premium_user' => $order->is_premium_user,
                'idempotent_replay' => $checkout['reused'],
            ]);
        } catch (ValidationException $exception) {
            return $this->responses->make(false, 'راجع تفاصيل الاشتراك قبل الدفع', [], 409,
                'course_checkout_changed', $exception->errors());
        } catch (AuthorizationException|ModelNotFoundException $exception) {
            return $this->responses->make(false, 'طلب الاشتراك غير متاح لحسابك', [], 403,
                'course_checkout_unavailable');
        } catch (\DomainException $exception) {
            return $this->responses->make(false, 'راجع تفاصيل الاشتراك قبل الدفع', [], 409,
                'course_checkout_changed');
        } catch (\UnexpectedValueException $exception) {
            // Branch on the typed reason, never on the diagnostic message.
            $reason = $exception instanceof KashierCheckoutConflict
                ? $exception->reason
                : KashierCheckoutConflict::IDEMPOTENCY_CONFLICT;
            $pendingCheckout = $reason === KashierCheckoutConflict::PENDING_CHECKOUT_EXISTS;
            $packageUnavailable = $reason === KashierCheckoutConflict::PACKAGE_NOT_AVAILABLE;
            $packageTermsChanged = $reason === KashierCheckoutConflict::PACKAGE_TERMS_CHANGED;
            $pendingOrder = $pendingCheckout
                ? Order::query()
                    ->where('user_id', $user->id)
                    ->where('payment_method', Order::PAYMENT_METHOD_KASHIER)
                    ->where('status', Order::STATUS_PENDING)
                    ->with('package')
                    ->latest('id')
                    ->first()
                : null;
            if ($pendingOrder) {
                $pendingOrder = $this->reconcileProviderOrder(
                    $pendingOrder,
                    (int) $package->id
                );
                if ($pendingOrder->isFinanciallyEffective()) {
                    return $this->completedCheckoutResponse($pendingOrder);
                }
                if ($pendingOrder->status === Order::STATUS_APPROVED) {
                    return $this->responses->make(
                        false,
                        'نراجع عملية الدفع السابقة',
                        [
                            'order_ref' => (string) $pendingOrder->order_ref,
                            'order_status' => (string) $pendingOrder->status,
                            'checkout_state' => 'payment_under_review',
                            'financial_status' => (string) $pendingOrder->financial_status,
                            'amount' => Money::ofEgp($pendingOrder->final_amount)->toFloat(),
                            'package' => [
                                'id' => (int) $pendingOrder->package_id,
                                'coins' => $pendingOrder->packageCoinAmount(),
                            ],
                        ],
                        409,
                        'payment_under_review'
                    );
                }
                if ($pendingOrder->status !== Order::STATUS_PENDING && $allowPendingRecovery) {
                    return $this->initiate($request, false, $user, $callbackUrl);
                }
                if ($pendingOrder->status === Order::STATUS_PENDING) {
                    return $this->pendingCheckoutResponse($pendingOrder, $callbackUrl, $browserCheckoutId);
                }
            }

            return $this->responses->make(
                false,
                $pendingCheckout
                    ? 'لديك عملية دفع قيد التأكيد'
                    : ($packageUnavailable
                        ? 'الباقة غير متاحة الآن'
                        : ($packageTermsChanged
                            ? "تغيّرت تفاصيل الباقة\nراجعها قبل الدفع"
                            : "تغيّر طلب الدفع أثناء التنفيذ\nأعد المحاولة")),
                [],
                409,
                $reason
            );
        } catch (\Throwable $exception) {
            Log::error('Kashier order creation failed', [
                'user_id' => $user->id,
                'package_id' => $package->id,
                'order_ref' => $orderRef,
                'exception' => $exception::class,
                'error_fingerprint' => hash('sha256', $exception->getMessage()),
            ]);

            return $this->responses->make(false, 'تعذّر بدء الدفع', [], 500);
        }

        try {
            $hppUrl = $this->kashier->getHppUrl(
                $orderRef,
                Money::ofEgp($order->final_amount)->toDecimalString(),
                'EGP',
                $callbackUrl
            );
        } catch (\Throwable $exception) {
            report($exception);

            // No hosted-payment URL was handed to the learner, so this local
            // intent cannot be chargeable. Closing it here prevents a gateway
            // configuration/network error from becoming a phantom pending
            // checkout that blocks every later attempt.
            try {
                $order = $this->settlements->cancelPendingOrder($order, [
                    'verified_via' => 'hpp_url_generation_failed',
                    'failure_class' => $exception::class,
                ]);
            } catch (\Throwable $cancellationException) {
                report($cancellationException);
            }

            return $this->responses->make(
                false,
                "الدفع غير متاح الآن\nحاول بعد لحظات",
                [],
                503,
                'checkout_temporarily_unavailable'
            );
        }

        Log::info('Kashier HPP URL generated', [
            'order_ref' => $orderRef,
            'user_id' => $user->id,
        ]);

        return $this->responses->make(true, 'تم تجهيز صفحة الدفع', [
            'checkout_state' => 'created',
            'course_checkout_id' => $validated['course_checkout_id'] ?? null,
            'payment_url' => $browserCheckoutId !== null
                ? app(CourseBrowserPaymentService::class)->urlFor($order, $browserCheckoutId)
                : $hppUrl,
            'order_ref' => $orderRef,
            'idempotency_key' => $order->checkout_request_key,
            'checkout_expires_at' => $order->checkout_expires_at?->toIso8601String(),
            'amount' => $order->final_amount,
            'package' => [
                'id' => $package->id,
                'name_ar' => $package->name_ar,
                'name_en' => $package->name_en,
                'coins' => $order->packageCoinAmount(),
            ],
        ]);
    }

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
        if ($reconcile && $order->payment_method === Order::PAYMENT_METHOD_KASHIER && $order->isFinanciallyEffective()) {
            // The capture can commit before course fulfillment runs. A return
            // from the app resumes the same authorized checkout by funding ID.
            try {
                $this->courseCheckouts->resumeFundingOrder($order);
            } catch (\Throwable $exception) {
                // Payment is confirmed. The scheduled checkout recovery still
                // owns the pending course if this attempt cannot complete it.
                report($exception);
            }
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
                $this->settlements->recordFinancialReversal(
                    $order,
                    $reversalType,
                    (string) $providerStatus,
                    $this->evidence->transactionId($provider),
                    $provider
                );
                $order = $order->fresh(['package']);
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
        Order $order,
        ?int $replacementPackageId = null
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

                return $order->fresh(['package']);
            }
        }

        $providerStatus = $this->evidence->status($apiResponse);
        if ($reversalType = $this->evidence->reversalType((string) $providerStatus)) {
            $this->settlements->recordFinancialReversal(
                $order,
                $reversalType,
                (string) $providerStatus,
                $this->evidence->transactionId($apiResponse),
                $apiResponse ?? []
            );

            return $order->fresh(['package']);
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
        if ($providerStatus === 'NOT_FOUND' && $replacementPackageId !== null) {
            // A new idempotency key is a new learner intent. Once Kashier
            // proves the older reference does not exist, that local row must
            // not block a fresh attempt even when both target one package.
            return $this->settlements->cancelPendingOrder($order, [
                'verified_via' => 'kashier_api_checkout_replacement',
                'provider_status' => $providerStatus,
                'replaced_by_package_id' => $replacementPackageId,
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

    private function pendingCheckoutResponse(Order $order, string $callbackUrl, ?string $browserCheckoutId = null): JsonResponse
    {
        $paymentUrl = null;
        if ($order->financial_status !== Order::FINANCIAL_REVIEW_REQUIRED) {
            try {
                $paymentUrl = $browserCheckoutId !== null
                    ? app(CourseBrowserPaymentService::class)->urlFor($order, $browserCheckoutId)
                    : $this->kashier->getHppUrl(
                        (string) $order->order_ref,
                        Money::ofEgp($order->final_amount)->toDecimalString(),
                        'EGP',
                        $callbackUrl
                    );
            } catch (\Throwable $exception) {
                report($exception);
            }
        }

        $unavailableForCurrentCourse = $browserCheckoutId !== null && $paymentUrl === null;

        return $this->responses->make(
            false,
            $unavailableForCurrentCourse ? 'نراجع عملية الدفع السابقة' : 'لديك محاولة دفع مفتوحة',
            [
                'order_ref' => (string) $order->order_ref,
                'status' => (string) $order->status,
                'checkout_state' => $this->checkoutState($order),
                'payment_url' => $paymentUrl,
                'checkout_expires_at' => $order->checkout_expires_at?->toIso8601String(),
                'amount' => $order->final_amount,
                'package' => [
                    'id' => (int) $order->package_id,
                    'coins' => $order->packageCoinAmount(),
                ],
            ],
            409,
            $unavailableForCurrentCourse ? 'payment_under_review' : 'pending_checkout_exists'
        );
    }

    private function completedCheckoutResponse(Order $order): JsonResponse
    {
        $order->loadMissing('package');

        return $this->responses->make(true, 'تمت معالجة عملية الدفع', [
            'order_ref' => (string) $order->order_ref,
            'order_status' => (string) $order->status,
            'checkout_state' => 'paid',
            'financial_status' => (string) $order->financial_status,
            'transaction_id' => $order->transaction_id,
            'coins_added' => $order->packageCoinAmount(),
            'package' => $order->package ? [
                'id' => (int) $order->package->id,
                'name_ar' => (string) $order->package->name_ar,
                'name_en' => (string) $order->package->name_en,
                'coins' => $order->packageCoinAmount(),
            ] : null,
        ]);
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
