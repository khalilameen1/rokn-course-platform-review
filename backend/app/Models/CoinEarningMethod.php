<?php

namespace App\Models;

use App\Services\PublicAppSettingsService;
use App\Services\WhatsAppLinkService;
use App\Support\DatabaseCapabilities;
use App\Traits\RecordsStaffChanges;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Facades\DB;

/**
 * @property int|null $total_claim_limit
 * @property string|null $campaign_key
 * @property int $user_earnings_count withCount('userEarnings')
 * @property bool $completed_by_learner withExists on the learner's earnings
 * @property bool $is_consumed learner catalogue state, not a column
 * @property string $task_state learner catalogue state, not a column
 * @property int $claim_wait_seconds remaining wait for this learner, not a column
 */
class CoinEarningMethod extends Model
{
    use RecordsStaffChanges;
    use SoftDeletes;

    public const AUTHORING_DEFAULTS = [
        'requires_external_visit' => true,
        'verification_delay_seconds' => 3,
        'sort_order' => 100,
        'is_active' => false,
        'is_repeatable' => false,
    ];

    public const MAX_SORT_ORDER = 10000;

    public const MAX_ACTION_URL_LENGTH = 2000;

    public const MAX_CAMPAIGN_KEY_LENGTH = 80;

    public const CAMPAIGN_KEY_PATTERN = '/^[A-Za-z0-9._:-]+$/';

    public const MAX_VERIFICATION_DELAY_SECONDS = 300;

    public const MAX_TOTAL_CLAIMS = 10000000;

    public const AUTOMATIC_ACTION_KEYS = ['register', 'welcome_bonus'];

    public static function bootSoftDeletes(): void
    {
        if (
            DatabaseCapabilities::hasTable('coin_earning_methods')
            && DatabaseCapabilities::hasColumn('coin_earning_methods', 'deleted_at')
        ) {
            static::addGlobalScope(new SoftDeletingScope);
        }
    }

    protected $fillable = [
        'title_ar',
        'title_en',
        'coins_amount',
        'action_key',
        'campaign_key',
        'action_url',
        'requires_external_visit',
        'verification_delay_seconds',
        'starts_at',
        'ends_at',
        'total_claim_limit',
        'sort_order',
        'is_active',
        'is_repeatable',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'is_repeatable' => 'boolean',
        'requires_external_visit' => 'boolean',
        'verification_delay_seconds' => 'integer',
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
        'total_claim_limit' => 'integer',
        'sort_order' => 'integer',
    ];

    protected static function booted(): void
    {
        static::updating(function (CoinEarningMethod $method): void {
            $hasStarted = $method->attempts()->exists() || $method->userEarnings()->exists();
            if ($hasStarted && $method->isDirty([
                'action_key',
                'campaign_key',
                'coins_amount',
                'starts_at',
                'requires_external_visit',
                'verification_delay_seconds',
            ])) {
                throw new \DomainException(
                    'بدأت هذه الحملة بالفعل. أوقفها وأنشئ حملة جديدة لتغيير عقد المكافأة.'
                );
            }

            if ($method->isDirty('total_claim_limit') && $method->total_claim_limit !== null) {
                $claimed = $method->userEarnings()->count();
                if ((int) $method->total_claim_limit < $claimed) {
                    throw new \DomainException('سقف الحملة لا يمكن أن يقل عن المطالبات المنفذة.');
                }
            }
        });
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true)
            ->where(function ($window): void {
                $window->whereNull('starts_at')->orWhere('starts_at', '<=', now());
            })
            ->where(function ($window): void {
                $window->whereNull('ends_at')->orWhere('ends_at', '>', now());
            });
    }

    public function scopeWithClaimLimitUsage($query)
    {
        return $query->withCount(['userEarnings' => fn ($earnings) => $earnings
            ->whereNotNull('coin_earning_methods.total_claim_limit')]);
    }

    /**
     * Dashboard editing retains incomplete drafts and excludes automatic rewards.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeWithoutAutomaticRewards(Builder $query): Builder
    {
        return $query->where(function (Builder $tasks): void {
            $tasks->whereNull('action_key')
                ->orWhereNotIn(DB::raw('LOWER(TRIM(action_key))'), self::AUTOMATIC_ACTION_KEYS);
        });
    }

    public static function normalizeActionKey(?string $key): string
    {
        return strtolower(trim($key ?? ''));
    }

    public function hasManualReward(): bool
    {
        $actionKey = self::normalizeActionKey($this->action_key);

        return $actionKey !== ''
            && ! in_array($actionKey, self::AUTOMATIC_ACTION_KEYS, true)
            && (int) $this->coins_amount > 0;
    }

    public function isLearnerTask(): bool
    {
        return $this->isAvailableNow() && $this->hasManualReward();
    }

    public function canBeOffered(int $knownClaimCount): bool
    {
        return $this->isLearnerTask()
            && $this->hasUsableDestination()
            && $this->hasClaimCapacity($knownClaimCount);
    }

    /** @return HasMany<UserCoinEarning, $this> */
    public function userEarnings(): HasMany
    {
        return $this->hasMany(UserCoinEarning::class, 'coin_earning_method_id');
    }

    /** @return HasMany<UserCoinTaskAttempt, $this> */
    public function attempts(): HasMany
    {
        return $this->hasMany(UserCoinTaskAttempt::class);
    }

    public function hasClaimCapacity(?int $knownClaimCount = null): bool
    {
        return $this->total_claim_limit === null
            || ($knownClaimCount ?? $this->userEarnings()->count()) < (int) $this->total_claim_limit;
    }

    public function lockForClaim(): self
    {
        // Unlimited campaigns can share the authoring lock across learners.
        $wasLimited = $this->total_claim_limit !== null;
        $method = self::withTrashed()->lock($wasLimited)->findOrFail($this->getKey());
        if (! $wasLimited && $method->total_claim_limit !== null) {
            $method = self::withTrashed()->lockForUpdate()->findOrFail($this->getKey());
        }

        return $method;
    }

    public function acceptsClaimUnderLock(): bool
    {
        return $this->isLearnerTask() && $this->hasRemainingClaimUnderLock();
    }

    public function hasRemainingClaimUnderLock(): bool
    {
        // A transaction can have an older consistent read view even after it
        // acquires the campaign lock. Locking reads include committed claims.
        if ($this->total_claim_limit === null) {
            return true;
        }

        return $this->total_claim_limit > 0 && ! $this->userEarnings()->select('id')
            ->offset($this->total_claim_limit - 1)->limit(1)->sharedLock()->exists();
    }

    public function isAvailableNow(): bool
    {
        return ! $this->trashed()
            && (bool) $this->is_active
            && ($this->starts_at === null || ! $this->starts_at->isFuture())
            && ($this->ends_at === null || $this->ends_at->isFuture());
    }

    public function resolvedActionUrl(): ?string
    {
        $url = trim((string) $this->action_url);
        if ($url === '') {
            $channel = $this->socialChannel();
            if ($channel !== null) {
                $settings = app(PublicAppSettingsService::class)->snapshot();
                $url = trim((string) ($settings['social_media'][$channel] ?? ''));
            }
        }

        return self::isTrustedActionUrl($url) ? $url : null;
    }

    public function learnerTitleAr(): string
    {
        $key = self::normalizeActionKey($this->action_key);
        $title = trim((string) ($this->title_ar ?: $this->title_en));

        if (! $this->titleRevealsMechanism($title) && $title !== '') {
            return $title;
        }

        if (str_contains($key, 'coin_guide')) {
            return 'تعرّف إلى رصيد ركن';
        }
        if (str_contains($key, 'instagram')) {
            return 'تابعنا على إنستجرام';
        }
        if (str_contains($key, 'tiktok')) {
            return 'تابعنا على تيك توك';
        }
        if (str_contains($key, 'facebook')) {
            return 'تابعنا على فيسبوك';
        }
        if (str_contains($key, 'youtube')) {
            return 'اشترك في قناتنا على يوتيوب';
        }
        if ($key === 'link_whatsapp') {
            return 'اربط واتسابك بركن';
        }

        return 'مهمة مكافأة';
    }

    public function learnerTitleEn(): string
    {
        $key = self::normalizeActionKey($this->action_key);
        $title = trim((string) ($this->title_en ?: $this->title_ar));

        if (! $this->titleRevealsMechanism($title) && $title !== '') {
            return $title;
        }

        if (str_contains($key, 'coin_guide')) {
            return 'Learn about your Rokn balance';
        }
        if (str_contains($key, 'instagram')) {
            return 'Follow us on Instagram';
        }
        if (str_contains($key, 'tiktok')) {
            return 'Follow us on TikTok';
        }
        if (str_contains($key, 'facebook')) {
            return 'Follow us on Facebook';
        }
        if (str_contains($key, 'youtube')) {
            return 'Subscribe to our YouTube channel';
        }
        if ($key === 'link_whatsapp') {
            return 'Link WhatsApp to Rokn';
        }

        return 'Reward task';
    }

    public function hasUsableDestination(): bool
    {
        if ($this->action_key === 'link_whatsapp') {
            return (bool) config('whatsapp.enabled')
                && WhatsAppLinkService::configuredBotPhone() !== null;
        }

        return ! $this->requires_external_visit || $this->resolvedActionUrl() !== null;
    }

    public static function isTrustedActionUrl(?string $value): bool
    {
        $parts = parse_url(trim((string) $value));
        if (! is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https') {
            return false;
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        $host = strtolower((string) ($parts['host'] ?? ''));
        foreach (config('learner_contracts.reward_task_hosts') as $root) {
            if ($host === $root || str_ends_with($host, ".{$root}")) {
                return true;
            }
        }

        return false;
    }

    private function socialChannel(): ?string
    {
        $key = self::normalizeActionKey($this->action_key);
        foreach (array_keys(config('learner_contracts.reward_social_actions')) as $channel) {
            if ($key === $channel || str_contains($key, $channel)) {
                return $channel;
            }
        }

        return null;
    }

    private function titleRevealsMechanism(string $title): bool
    {
        if (
            ($this->socialChannel() !== null || $this->action_key === 'link_whatsapp')
            && preg_match('/^(?:افتح|فتح|زر|زيارة|تصفح|open|visit|browse)\b/iu', $title) === 1
        ) {
            return true;
        }

        return preg_match(
            '/(?:افتح|فتح).*(?:ارجع|عد|المطالبة)|(?:ارجع|عد).*(?:استلم|طالب)|open.*return.*claim/iu',
            $title
        ) === 1;
    }
}
