<?php

namespace App\Models;

use App\Services\KashierGatewayEvidenceService;
use App\Support\CourseAccessPlanSnapshot;
use App\Support\Money;
use App\Support\PaymentEvidencePath;
use App\Traits\RecordsStaffChanges;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\URL;

/** @property string|null $purpose */
class Order extends Model
{
    use HasFactory,  SoftDeletes;
    use RecordsStaffChanges;

    protected $fillable = [
        'user_id',
        'course_id',
        'access_plan_id',
        'access_plan_snapshot',
        'parent_order_id',
        'purpose',
        'package_id',
        'package_coins',
        'course_code_id',
        'coupon_id',
        'coupon_code',
        'payment_method',
        'payment_method_id',
        'payment_screenshot',
        'order_ref',
        'checkout_request_key',
        'wallet_transaction_id',
        'checkout_expires_at',
        'transaction_id',
        'payment_gateway_response',
        'amount',
        'discount_amount',
        'final_amount',
        'gateway_gross_amount',
        'gateway_fee_amount',
        'gateway_net_amount',
        'gateway_currency',
        'gateway_settlement_status',
        'gateway_settled_at',
        'total_coins',
        'paid_coins',
        'reward_coins',
        'status',
        'financial_status',
        'notes',
        'approved_at',
        'reversed_at',
        'reversal_reason',
        'recovered_coins',
        'unrecovered_coins',
        'approved_by',
        'is_premium_user',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'final_amount' => 'decimal:2',
        'gateway_gross_amount' => 'decimal:2',
        'gateway_fee_amount' => 'decimal:2',
        'gateway_net_amount' => 'decimal:2',
        'gateway_settled_at' => 'datetime',
        'total_coins' => 'integer',
        'paid_coins' => 'integer',
        'reward_coins' => 'integer',
        'package_coins' => 'integer',
        'approved_at' => 'datetime',
        'checkout_expires_at' => 'datetime',
        'reversed_at' => 'datetime',
        'recovered_coins' => 'integer',
        'unrecovered_coins' => 'integer',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'deleted_at' => 'datetime',
        'payment_gateway_response' => 'array',
        'access_plan_snapshot' => 'array',
        'parent_order_id' => 'integer',
        'is_premium_user' => 'boolean',
        'wallet_transaction_id' => 'integer',
    ];

    public function getPaymentScreenshotUrlAttribute(): ?string
    {
        if (
            ! $this->exists
            || PaymentEvidencePath::from($this->getRawOriginal('payment_screenshot')) === null
        ) {
            return null;
        }

        return URL::temporarySignedRoute(
            'payment.evidence',
            now()->addMinutes(5),
            ['order' => $this->getKey()]
        );
    }

    // Payment methods
    const PAYMENT_METHOD_ONLINE = 'online';

    const PAYMENT_METHOD_COURSE_CODE = 'course_code';

    const PAYMENT_METHOD_WALLET = 'wallet';

    const PAYMENT_METHOD_WALLET_COINS = 'wallet_coins';

    const PAYMENT_METHOD_KASHIER = 'kashier';

    const PAYMENT_METHOD_GOOGLE_PLAY = 'google_play';

    const PAYMENT_METHOD_APP_STORE = 'app_store';

    public const KASHIER_CHECKOUT_TTL_MINUTES = 30;

    /** Write-once order intent; null is an ordinary course or package order. */
    public const PURPOSE_COURSE_PLAN_UPGRADE = 'course_plan_upgrade';

    public const COURSE_SALE_METHODS = [
        self::PAYMENT_METHOD_WALLET, self::PAYMENT_METHOD_WALLET_COINS, self::PAYMENT_METHOD_KASHIER,
    ];

    public function isCoursePlanUpgrade(): bool
    {
        return $this->purpose === self::PURPOSE_COURSE_PLAN_UPGRADE;
    }

    /** The purchased snapshot, never the package's current catalogue terms. */
    public function packageCoinAmount(): int
    {
        return max(0, (int) $this->package_coins);
    }

    public const PROVIDER_PAYMENT_METHODS = [
        self::PAYMENT_METHOD_KASHIER,
        self::PAYMENT_METHOD_GOOGLE_PLAY,
        self::PAYMENT_METHOD_APP_STORE,
    ];

    public function requiresProviderVerification(): bool
    {
        return in_array($this->payment_method, self::PROVIDER_PAYMENT_METHODS, true);
    }

    // Order statuses
    const STATUS_PENDING = 'pending';

    const STATUS_APPROVED = 'approved';

    const STATUS_REJECTED = 'rejected';

    const STATUS_CANCELLED = 'cancelled';

    const STATUS_FAILED = 'cancelled'; // Mapped to 'cancelled' to match orders table enum in MySQL

    public const FINANCIAL_PENDING = 'pending';

    public const FINANCIAL_SETTLED = 'settled';

    public const FINANCIAL_REJECTED = 'rejected';

    public const FINANCIAL_CANCELLED = 'cancelled';

    public const FINANCIAL_REFUNDED = 'refunded';

    public const FINANCIAL_CHARGEBACK = 'chargeback';

    public const FINANCIAL_REVERSED = 'reversed';

    public const FINANCIAL_PARTIALLY_RECOVERED = 'partially_recovered';

    public const FINANCIAL_REVIEW_REQUIRED = 'review_required';

    public const REVERSED_FINANCIAL_STATUSES = [
        self::FINANCIAL_REFUNDED,
        self::FINANCIAL_CHARGEBACK,
        self::FINANCIAL_REVERSED,
        self::FINANCIAL_PARTIALLY_RECOVERED,
    ];

    /**
     * Get the user that owns the order.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    /**
     * Get the course for this order.
     *
     * @return BelongsTo<Course, $this>
     */
    public function course(): BelongsTo
    {
        // Financial history must remain readable after a course is retired.
        return $this->belongsTo(Course::class)->withTrashed();
    }

    /**
     * Get the course code used for this order.
     *
     * @return BelongsTo<CourseCode, $this>
     */
    public function courseCode(): BelongsTo
    {
        return $this->belongsTo(CourseCode::class);
    }

    /**
     * Get the payment method used for this order.
     */
    public function paymentMethod(): BelongsTo
    {
        return $this->belongsTo(PaymentMethod::class);
    }

    /**
     * Get the coupon used for this order.
     */
    public function coupon(): BelongsTo
    {
        return $this->belongsTo(Coupon::class)->withTrashed();
    }

    /**
     * Get the admin who approved the order.
     */
    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /**
     * Get the bill for this order.
     */
    public function bill(): HasOne
    {
        return $this->hasOne(Bill::class);
    }

    /**
     * Get the package being purchased in this order.
     *
     * @return BelongsTo<Package, $this>
     */
    public function package(): BelongsTo
    {
        return $this->belongsTo(Package::class);
    }

    /** @return HasOne<StorePurchase, $this> */
    public function storePurchase(): HasOne
    {
        return $this->hasOne(StorePurchase::class);
    }

    /** @return BelongsTo<WalletTransaction, $this> */
    public function walletTransaction(): BelongsTo
    {
        return $this->belongsTo(WalletTransaction::class, 'wallet_transaction_id');
    }

    /** @return BelongsTo<CourseAccessPlan, $this> */
    public function accessPlan(): BelongsTo
    {
        return $this->belongsTo(CourseAccessPlan::class, 'access_plan_id');
    }

    public function parentOrder(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_order_id');
    }

    public function upgradeOrders(): HasMany
    {
        return $this->hasMany(self::class, 'parent_order_id');
    }

    /** @return HasMany<OrderFinancialEvent, $this> */
    public function financialEvents(): HasMany
    {
        return $this->hasMany(OrderFinancialEvent::class);
    }

    /** @return HasOne<PaymentReconciliationFinding, $this> */
    public function latestPaymentReconciliationFinding(): HasOne
    {
        return $this->hasOne(PaymentReconciliationFinding::class)->latestOfMany('last_seen_at');
    }

    /** @return HasOne<WalletCreditLot, $this> */
    public function paidCreditLot(): HasOne
    {
        return $this->hasOne(WalletCreditLot::class, 'source_order_id');
    }

    /** @return HasMany<WalletDebitAllocation, $this> */
    public function paidDebitAllocations(): HasMany
    {
        return $this->hasMany(WalletDebitAllocation::class, 'course_order_id');
    }

    /** @return HasMany<FinancialEntitlementHold, $this> */
    public function financialEntitlementHolds(): HasMany
    {
        return $this->hasMany(FinancialEntitlementHold::class, 'source_order_id');
    }

    protected static function booted(): void
    {
        static::saving(function (Order $order): void {
            if ($order->payment_method === self::PAYMENT_METHOD_KASHIER
                && $order->isDirty(['payment_gateway_response', 'payment_method'])
                && is_array($order->payment_gateway_response)) {
                $order->payment_gateway_response = app(KashierGatewayEvidenceService::class)
                    ->withStatusForFiltering($order->payment_gateway_response);
            }

            if (! $order->exists || $order->isDirty(['access_plan_id', 'access_plan_snapshot'])) {
                CourseAccessPlanSnapshot::assertValidForPlan(
                    $order->access_plan_id !== null ? (int) $order->access_plan_id : null,
                    $order->access_plan_snapshot
                );
            }
        });

        static::updating(function (Order $order): void {
            foreach (['total_coins', 'paid_coins', 'reward_coins', 'package_coins', 'checkout_request_key', 'checkout_expires_at', 'access_plan_id', 'access_plan_snapshot', 'parent_order_id', 'purpose'] as $field) {
                // Allocation is written once with the course order and is an
                // accounting fact, not editable dashboard metadata.
                if ($order->getOriginal($field) !== null && $order->isDirty($field)) {
                    throw new \LogicException('Course coin allocation is immutable.');
                }
            }

            if (in_array($order->getOriginal('payment_method'), self::PROVIDER_PAYMENT_METHODS, true)) {
                foreach ([
                    'user_id',
                    'order_ref',
                    'course_id',
                    'package_id',
                    'payment_method',
                    'amount',
                    'discount_amount',
                    'final_amount',
                    'is_premium_user',
                ] as $field) {
                    if ($order->isDirty($field)) {
                        throw new \LogicException('Issued payment checkout facts are immutable.');
                    }
                }

                if ($order->getOriginal('transaction_id') !== null && $order->isDirty('transaction_id')) {
                    throw new \LogicException('Payment transaction identity is write-once.');
                }

                foreach ([
                    'gateway_gross_amount',
                    'gateway_fee_amount',
                    'gateway_net_amount',
                    'gateway_currency',
                    'gateway_settled_at',
                ] as $settlementField) {
                    if ($order->getOriginal($settlementField) !== null && $order->isDirty($settlementField)) {
                        throw new \LogicException('Payment settlement facts are write-once.');
                    }
                }
            }
        });
    }

    /**
     * Scope to find an order by its unique order reference.
     */
    public function scopeByOrderRef($query, $ref)
    {
        return $query->where('order_ref', $ref);
    }

    /**
     * Scope for pending orders.
     */
    public function scopePending($query)
    {
        return $query->where('status', self::STATUS_PENDING);
    }

    /**
     * Scope for approved orders.
     */
    public function scopeApproved($query)
    {
        return $query->where('status', self::STATUS_APPROVED);
    }

    /**
     * Orders that still represent delivered, paid value. Operational approval
     * alone is insufficient because refunds and chargebacks intentionally keep
     * the original approval audit trail.
     */
    public function scopeFinanciallyEffective($query)
    {
        return $query
            ->where('status', self::STATUS_APPROVED)
            ->where('financial_status', self::FINANCIAL_SETTLED)
            ->whereNull('reversed_at');
    }

    /**
     * Check if order is pending.
     */
    public function isPending()
    {
        return $this->status === self::STATUS_PENDING;
    }

    /**
     * Check if order is approved.
     */
    public function isApproved()
    {
        return $this->status === self::STATUS_APPROVED;
    }

    public const CATALOGUE_CURRENCY = 'EGP';

    public const PROVIDER_CURRENCY_PENDING = 'PENDING';

    public function providerReportCurrency(): string
    {
        $currency = strtoupper(trim((string) $this->gateway_currency));

        return $currency !== '' ? $currency : match ($this->payment_method) {
            self::PAYMENT_METHOD_GOOGLE_PLAY, self::PAYMENT_METHOD_APP_STORE => self::PROVIDER_CURRENCY_PENDING,
            default => self::CATALOGUE_CURRENCY,
        };
    }

    public const GATEWAY_SETTLEMENT_TEST_PURCHASE = 'test_purchase';

    public const GATEWAY_SETTLEMENT_CATALOG_ESTIMATE = 'catalog_estimate';

    public const GATEWAY_SETTLEMENT_UNCONFIRMED = [
        self::GATEWAY_SETTLEMENT_TEST_PURCHASE, self::GATEWAY_SETTLEMENT_CATALOG_ESTIMATE,
    ];

    /** @return array{gateway_gross_amount:?string,gateway_fee_amount:?string,gateway_net_amount:?string} */
    public function providerAmounts(bool $includeTestEvidence = false): array
    {
        $status = $this->gateway_settlement_status;
        $hasAmounts = ! in_array($status, self::GATEWAY_SETTLEMENT_UNCONFIRMED, true)
            || ($includeTestEvidence && $status === self::GATEWAY_SETTLEMENT_TEST_PURCHASE);

        return [
            'gateway_gross_amount' => $hasAmounts ? $this->gateway_gross_amount : null,
            'gateway_fee_amount' => $hasAmounts ? $this->gateway_fee_amount : null,
            'gateway_net_amount' => $hasAmounts ? $this->gateway_net_amount : null,
        ];
    }

    public function isDirectCoursePayment(): bool
    {
        return $this->payment_method === self::PAYMENT_METHOD_KASHIER
            && $this->course_id !== null && $this->channel_id !== null;
    }

    public function canResolveFinancialReview(): bool
    {
        return $this->financial_status === self::FINANCIAL_REVIEW_REQUIRED
            && ($this->package_id !== null || ($this->isDirectCoursePayment()
                && $this->status === self::STATUS_APPROVED && $this->reversed_at !== null));
    }

    public function hasFinancialReversal(): bool
    {
        return $this->reversed_at !== null
            || in_array($this->financial_status, self::REVERSED_FINANCIAL_STATUSES, true);
    }

    public function isFinanciallyEffective(): bool
    {
        return $this->status === self::STATUS_APPROVED
            && $this->financial_status === self::FINANCIAL_SETTLED
            && $this->reversed_at === null;
    }

    public function fundsCourseAccess(): bool
    {
        return $this->isFinanciallyEffective()
            && $this->payment_method !== self::PAYMENT_METHOD_COURSE_CODE
            && ((int) $this->total_coins > 0 || Money::ofEgp($this->final_amount)->isPositive());
    }

    public function isPaidUpgradeFor(int $originalOrderId, int $userId, int $courseId): bool
    {
        return $this->fundsCourseAccess()
            && (int) $this->id !== $originalOrderId
            && $this->parent_order_id !== null
            && (int) $this->user_id === $userId
            && (int) $this->course_id === $courseId;
    }

    public function financialStatusLabel(): string
    {
        if ($this->isFinanciallyEffective()) {
            return 'مُعتمد وفعّال';
        }

        return match ($this->financial_status) {
            self::FINANCIAL_REFUNDED => 'مسترد',
            self::FINANCIAL_CHARGEBACK => 'اعتراض بنكي',
            self::FINANCIAL_REVERSED => 'معكوس',
            self::FINANCIAL_PARTIALLY_RECOVERED => 'استرداد جزئي',
            self::FINANCIAL_REVIEW_REQUIRED => 'مراجعة مالية',
            default => 'غير فعّال ماليًا',
        };
    }

    public function isCheckoutExpired(): bool
    {
        $deadline = $this->checkout_expires_at;
        if ($deadline === null && $this->payment_method === self::PAYMENT_METHOD_KASHIER && $this->package_id !== null) {
            $deadline = $this->created_at?->copy()->addMinutes(self::KASHIER_CHECKOUT_TTL_MINUTES);
        }

        return $deadline !== null && $deadline->lt(self::checkoutClock());
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeWithExpiredCheckout(Builder $query): Builder
    {
        $at = self::checkoutClock();
        $legacyCutoff = $at->copy()->subMinutes(self::KASHIER_CHECKOUT_TTL_MINUTES);

        return $query->where(function (Builder $expired) use ($at, $legacyCutoff): void {
            $expired->where(function (Builder $stored) use ($at): void {
                $stored->whereNotNull('checkout_expires_at')->where('checkout_expires_at', '<', $at);
            })->orWhere(function (Builder $legacy) use ($legacyCutoff): void {
                // Only legacy Kashier package orders have a deadline reconstructed from creation.
                $legacy->whereNull('checkout_expires_at')
                    ->where('payment_method', self::PAYMENT_METHOD_KASHIER)
                    ->whereNotNull('package_id')
                    ->whereNotNull('created_at')
                    ->where('created_at', '<', $legacyCutoff);
            });
        });
    }

    private static function checkoutClock(): CarbonInterface
    {
        // The order column and signed redirect both use whole seconds.
        return now()->startOfSecond();
    }

    /**
     * Check if order is rejected.
     */
    public function isRejected()
    {
        return $this->status === self::STATUS_REJECTED;
    }
}
