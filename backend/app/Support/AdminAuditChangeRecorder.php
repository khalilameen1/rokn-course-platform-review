<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\About;
use App\Models\Contact;
use App\Models\FeedbackReport;
use App\Models\SupportCaseMessage;
use App\Models\PaymentReconciliationFinding;
use App\Models\PlaybackSession;
use App\Models\BunnyVideoCleanupCandidate;
use App\Models\ApiToken;
use App\Models\CoinEarningMethod;
use App\Models\Coupon;
use App\Models\Course;
use App\Models\CourseAccessPlan;
use App\Models\CourseCode;
use App\Models\DesignSetting;
use App\Models\OperatingCostPool;
use App\Models\Order;
use App\Models\OrderFinancialEvent;
use App\Models\OutboxEvent;
use App\Models\Package;
use App\Models\ProductFeatureFlag;
use App\Models\ProjectSubmission;
use App\Models\RewardRule;
use App\Models\Setting;
use App\Models\StaffMember;
use App\Models\StaffRole;
use App\Models\User;
use App\Models\WalletTransaction;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Captures old/new values of allow-listed fields while one audited dashboard
 * mutation runs. Spatie Activitylog supplies ordinary model changes;
 * explicit operations cover quiet writes and permission pivots.
 *
 * Query-builder updates are not observed unless their owner records a
 * specific operation. Only allow-listed fields include values. Settings changes
 * that can contain secrets, contact details or document text record field
 * names without copying their contents.
 */
final class AdminAuditChangeRecorder
{
    /** @var array<class-string<Model>, list<string>> */
    public const FIELDS = [
        Contact::class => ['read', 'resolution_status', 'resolved_by', 'resolved_user_id', 'resolved_at'],
        FeedbackReport::class => ['status', 'priority', 'assigned_to', 'resolution_kind', 'version'],
        SupportCaseMessage::class => ['feedback_report_id', 'author_id', 'author_type', 'visibility'],
        PaymentReconciliationFinding::class => ['state', 'resolved_by', 'resolved_at'],
        PlaybackSession::class => ['ended_at', 'end_reason'],
        BunnyVideoCleanupCandidate::class => ['reviewed_by', 'reviewed_at', 'requires_review'],
        Course::class => ['path_id', 'price', 'price_before_discount', 'is_coming_soon', 'is_catalog_visible'],
        CourseAccessPlan::class => [
            'price_egp', 'price_coins', 'minimum_paid_coins', 'is_active', 'chat_enabled', 'chat_message_limit',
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
        CoinEarningMethod::class => ['action_key', 'action_url', 'requires_external_visit', 'verification_delay_seconds', 'campaign_key', 'starts_at', 'ends_at', 'coins_amount', 'total_claim_limit', 'is_active', 'is_repeatable'],
        RewardRule::class => ['coins_amount', 'interval_count', 'daily_cap', 'rolling_30_day_cap', 'is_active'],
        OperatingCostPool::class => ['service_key', 'course_id', 'period_start', 'period_end', 'amount', 'currency', 'fx_rate_to_egp', 'is_final'],
        Setting::class => [
            'device_login_policy', 'recommended_social_provider', 'rewards_help_ar', 'rewards_help_en',
            'direct_checkout_discount_percent', 'max_course_promotion_percent', 'welcome_bonus_coins',
            'reward_coin_piastres', 'reward_discount_percent', 'recommended_provider_bonus_coins', 'reward_balance_cap', 'max_reward_contribution_per_course',
            'openrouter_usd_to_egp_rate', 'bunny_enabled', 'bunny_library_id',
            'ai_global_daily_request_limit', 'ai_global_daily_token_budget', 'ai_global_monthly_token_budget',
        ],
        ProjectSubmission::class => ['review_status', 'review_source', 'score', 'reviewed_by', 'reviewed_at'],
        User::class => ['role', 'active'],
        StaffRole::class => ['name', 'guard_name'],
    ];

    private static ?self $current = null;

    /** @var list<array<string, mixed>> */
    private array $entries = [];

    public static function begin(): self
    {
        return self::$current = new self;
    }

    public static function isRecording(): bool
    {
        return self::$current !== null;
    }

    public static function fieldsFor(Model $model): array
    {
        return self::FIELDS[$model::class] ?? [];
    }

    public static function recordModelChanges(Model $model, string $event, array $changes): void
    {
        $recorder = self::$current;
        if ($recorder === null) {
            return;
        }
        $changed = match ($event) {
            'updated' => $model->getChanges(),
            'deleted' => $model->getRawOriginal(),
            default => $model->getAttributes(),
        };
        // Log only fields this write supplied, not defaults loaded by a fresh model.
        $allowed = array_intersect_key(array_fill_keys(self::FIELDS[$model::class] ?? [], true), $changed);
        $old = array_map($recorder->auditValue(...), array_intersect_key($changes['old'] ?? [], $allowed));
        $new = array_map($recorder->auditValue(...), array_intersect_key($changes['attributes'] ?? [], $allowed));
        $redacted = array_fill_keys(array_intersect(self::redactedFields($model, $event), array_keys($changed)), '[redacted]');
        if ($event === 'deleted') {
            $old += $redacted;
        } else {
            $new += $redacted;
        }
        if ($old !== [] || $new !== []) {
            $recorder->append($model, $event, $old, $new);
        }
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
        $fields = self::FIELDS[$model::class] ?? [];
        $redacted = self::redactedFields($model, $event);
        if ($fields === [] && $redacted === []) {
            return;
        }

        $present = match ($event) {
            'updated' => $model->getChanges(),
            'deleted' => $model->getRawOriginal(),
            default => $model->getAttributes(),
        };
        $keys = collect($fields)->filter(fn (string $field): bool => array_key_exists($field, $present));
        self::recordModelChanges($model, $event, [
            'old' => $event === 'created' ? [] : $keys->mapWithKeys(fn (string $field): array => [
                $field => $original === null ? $model->getOriginal($field) : ($original[$field] ?? null),
            ])->all() + array_fill_keys(array_intersect($redacted, array_keys($present)), '[redacted]'),
            'attributes' => $event === 'deleted' ? [] : $keys->mapWithKeys(fn (string $field): array => [
                $field => $model->getAttribute($field),
            ])->all() + array_fill_keys(array_intersect($redacted, array_keys($present)), '[redacted]'),
        ]);
    }

    private static function redactedFields(Model $model, string $event): array
    {
        return match ($model::class) {
            About::class => ManagedContentPage::fields(),
            DesignSetting::class => $model->getFillable(),
            Setting::class => [
                'bunny_cdn_hostname', 'bunny_storage_zone_name', 'bunny_api_key_secret',
                'bunny_storage_password_secret', 'bunny_security_key_secret', 'ai_plan_policy',
            ],
            User::class => $event === 'updated' && in_array($model->role, ['admin', 'moderator'], true)
                ? ['email', 'password', 'phone'] : [],
            default => [],
        };
    }

    /** Spatie role assignments update a pivot without an Eloquent event on the member. */
    public static function recordStaffRoles(StaffMember $member, array $before, array $after): void
    {
        if ($before !== $after) {
            self::$current?->append($member, 'updated', [
                'role_ids' => array_keys($before), 'role_names' => array_values($before),
            ], [
                'role_ids' => array_keys($after), 'role_names' => array_values($after),
            ], context: ['user_id' => (int) $member->user_id]);
        }
    }

    public static function recordRolePermissions(StaffRole $role, array $before, array $after): void
    {
        if ($before !== $after) {
            self::$current?->append($role, 'updated', ['permissions' => $before], ['permissions' => $after]);
        }
    }

    public static function recordSitePreferences(Setting $settings, array $previous, array $updated): void
    {
        $old = [];
        $new = [];
        foreach ($updated as $field => $value) {
            if ($previous[$field] === $value) {
                continue;
            }
            if ($field === 'english_translation') {
                $old[$field] = $previous[$field];
                $new[$field] = $value;
            } else {
                $new[$field] = '[redacted]';
            }
        }
        if ($new !== []) {
            self::$current?->append($settings, 'updated', $old, $new);
        }
    }

    public static function recordStaffSecurityAction(User $staff, string $action): void
    {
        self::$current?->append($staff, 'updated', [], [$action => true]);
    }

    public static function recordSessionRevocation(ApiToken $session): void
    {
        // The model key is a bearer hash. Only the dashboard session UUID belongs in the audit trail.
        self::$current?->append($session, 'updated', ['revoked_at' => null], [
            'revoked_at' => $session->revoked_at?->format(DATE_ATOM),
        ], (string) $session->session_id);
    }

    public static function recordDeviceReset(User $student): void
    {
        self::$current?->append($student, 'updated', ['device_locked' => true], ['device_locked' => false]);
    }

    public static function recordOutboxRecovery(OutboxEvent $event, string $operation, string $reason): void
    {
        self::$current?->append($event, $operation, ['status' => OutboxEvent::STATUS_FAILED], [
            'status' => $event->status,
            'reason' => trim($reason),
        ]);
    }

    public static function recordFailedJobAcknowledgement(int $id, string $queue, string $reason): void
    {
        self::$current?->appendAfterCommit(DB::connection(), [
            'subject' => 'FailedJob',
            'id' => (string) $id,
            'event' => 'acknowledged',
            'old' => ['queue' => $queue],
            'attributes' => ['reason' => trim($reason)],
        ]);
    }

    private function append(Model $model, string $event, array $old, array $new, ?string $subjectId = null, array $context = []): void
    {
        $this->appendAfterCommit($model->getConnection(), [
            'subject' => class_basename($model),
            'id' => $subjectId ?? (string) $model->getKey(),
            'event' => $event,
            'old' => $old,
            'attributes' => $new,
        ] + $context);
    }

    private function appendAfterCommit(Connection $connection, array $entry): void
    {
        // Keep every allowed change in a committed batch. Laravel discards
        // callbacks for rolled-back writes and runs this immediately outside a transaction.
        $connection->afterCommit(function () use ($entry): void {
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
