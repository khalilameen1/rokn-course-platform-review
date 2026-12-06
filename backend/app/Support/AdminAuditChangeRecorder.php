<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\CoinEarningMethod;
use App\Models\Coupon;
use App\Models\Course;
use App\Models\CourseAccessPlan;
use App\Models\CourseCode;
use App\Models\OperatingCostPool;
use App\Models\Order;
use App\Models\OrderFinancialEvent;
use App\Models\Package;
use App\Models\ProductFeatureFlag;
use App\Models\RewardRule;
use App\Models\StaffMember;
use App\Models\Setting;
use App\Models\User;
use App\Models\WalletTransaction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Event;

/**
 * Captures old/new values of allow-listed fields while one audited dashboard
 * mutation runs, in the shape spatie/laravel-activitylog stores
 * (`old` and `attributes` per subject). Pattern only; no package code.
 *
 * Only Eloquent model events are observed, so query-builder bulk updates are
 * not captured. Fields are allow-listed per model: commercial terms, coin
 * amounts, coupon limits and roles. Credentials, tokens, secrets and personal
 * contact data are never listed and therefore never copied.
 */
final class AdminAuditChangeRecorder
{
    /** @var array<class-string<Model>, list<string>> */
    public const FIELDS = [
        Course::class => ['path_id', 'price', 'price_before_discount', 'is_coming_soon', 'is_catalog_visible'],
        CourseAccessPlan::class => [
            'price_coins', 'minimum_paid_coins', 'is_active', 'chat_enabled', 'chat_message_limit',
            'projects_enabled', 'certificate_enabled', 'project_feedback_level', 'delivery_cost_usd',
            'ai_budget_usd', 'project_feedback_budget_usd', 'project_followup_budget_usd',
        ],
        Package::class => [
            'price', 'coins', 'is_active', 'direct_enabled',
            'apple_enabled', 'apple_product_id', 'google_enabled', 'google_product_id',
        ],
        Order::class => [
            'status', 'financial_status', 'amount', 'final_amount',
            'gateway_gross_amount', 'gateway_fee_amount', 'gateway_net_amount',
            'gateway_currency', 'gateway_settlement_status', 'gateway_settled_at',
            'recovered_coins', 'unrecovered_coins',
        ],
        OrderFinancialEvent::class => ['order_id', 'event_type', 'recovered_coins', 'unrecovered_coins'],
        WalletTransaction::class => ['direction', 'category', 'amount', 'source_type', 'source_id'],
        Coupon::class => ['code', 'course_id', 'balance', 'max_redemptions', 'starts_at', 'expiry_date', 'active'],
        CourseCode::class => ['type', 'course_id', 'lesson_id', 'lesson_ids', 'allowed_email_domains', 'start_date', 'max_uses', 'expiry_date', 'is_active', 'is_grant'],
        ProductFeatureFlag::class => ['key', 'enabled', 'rollout_percentage', 'expires_at', 'reason'],
        CoinEarningMethod::class => ['campaign_key', 'starts_at', 'ends_at', 'coins_amount', 'total_claim_limit', 'is_active', 'is_repeatable'],
        RewardRule::class => ['coins_amount', 'interval_count', 'daily_cap', 'rolling_30_day_cap', 'is_active'],
        OperatingCostPool::class => ['service_key', 'course_id', 'period_start', 'period_end', 'allocation_driver', 'amount', 'currency', 'fx_rate_to_egp', 'is_final'],
        Setting::class => [
            'direct_checkout_discount_percent', 'max_course_promotion_percent', 'welcome_bonus_coins',
            'recommended_provider_bonus_coins', 'reward_balance_cap', 'max_reward_contribution_per_course',
            'daily_reward_coins', 'daily_reward_rolling_30_day_cap', 'streak_reward_days',
            'streak_reward_coins', 'streak_reward_rolling_30_day_cap', 'study_reward_coins',
            'study_reward_minutes', 'study_reward_daily_cap', 'study_reward_rolling_30_day_cap',
            'first_project_reward_coins', 'course_completion_reward_coins',
            'course_completion_rolling_30_day_cap', 'openrouter_usd_to_egp_rate',
        ],
        User::class => ['role', 'active'],
    ];

    /** Dispatcher the listener is registered on (one per application instance). */
    private static ?\WeakReference $listeningOn = null;

    private static ?self $current = null;

    /** @var list<array<string, mixed>> */
    private array $entries = [];

    public static function begin(): self
    {
        $dispatcher = Event::getFacadeRoot();
        if (self::$listeningOn?->get() !== $dispatcher) {
            foreach (['created', 'updated', 'deleted'] as $event) {
                $dispatcher->listen("eloquent.{$event}: *", static function (string $name, array $payload) use ($event): void {
                    $model = $payload[0] ?? null;
                    if (self::$current && $model instanceof Model) {
                        self::$current->capture($event, $model);
                    }
                });
            }
            self::$listeningOn = \WeakReference::create($dispatcher);
        }

        return self::$current = new self;
    }

    /** @return list<array<string, mixed>> */
    public function finish(): array
    {
        if (self::$current === $this) {
            self::$current = null;
        }

        return $this->entries;
    }

    /**
     * Preserve the audit trail for a deliberately event-free Eloquent save.
     *
     * @param  array<string,mixed>  $original  The model's cast original values before it was saved.
     */
    public static function recordQuietUpdate(Model $model, array $original): void
    {
        self::$current?->capture('updated', $model, $original);
    }

    /** @param array<string,mixed>|null $original */
    private function capture(string $event, Model $model, ?array $original = null): void
    {
        $fields = self::FIELDS[$model::class] ?? null;
        if ($fields === null) {
            return;
        }

        $present = match ($event) {
            'updated' => $model->getChanges(),
            'deleted' => $model->getRawOriginal(),
            default => $model->getAttributes(),
        };
        $keys = collect($fields)->filter(fn (string $field): bool => array_key_exists($field, $present));
        $old = $event === 'created' ? [] : $keys->mapWithKeys(fn (string $field): array => [
            $field => $this->auditValue($original === null ? $model->getOriginal($field) : ($original[$field] ?? null)),
        ])->all();
        $new = $event === 'deleted' ? [] : $keys->mapWithKeys(fn (string $field): array => [
            $field => $this->auditValue($model->getAttribute($field)),
        ])->all();
        if ($old === [] && $new === []) {
            return;
        }

        $this->append($model, $event, $old, $new);
    }

    /** Spatie role assignments update a pivot without an Eloquent event on the member. */
    public static function recordStaffRoles(StaffMember $member, array $before, array $after): void
    {
        if ($before !== $after) {
            self::$current?->append($member, 'updated', ['role_ids' => $before], ['role_ids' => $after]);
        }
    }

    private function append(Model $model, string $event, array $old, array $new): void
    {
        $entry = [
            'subject' => class_basename($model),
            'id' => (string) $model->getKey(),
            'event' => $event,
            'old' => $old,
            'attributes' => $new,
        ];
        // Keep every allowed change in a committed batch. Laravel discards
        // callbacks for rolled-back writes and runs this immediately outside a transaction.
        $model->getConnection()->afterCommit(function () use ($entry): void {
            $this->entries[] = $entry;
        });
    }

    private function auditValue(mixed $value): string|int|float|bool|array|null
    {
        if (is_array($value)) {
            return array_map($this->auditValue(...), $value);
        }
        if ($value === null || is_scalar($value)) {
            return is_string($value) ? mb_substr($value, 0, 255) : $value;
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->format(DATE_ATOM);
        }
        if ($value instanceof \BackedEnum) {
            return $value->value;
        }

        return get_debug_type($value);
    }
}
