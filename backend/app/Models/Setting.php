<?php

namespace App\Models;

use App\Services\PublicAppSettingsService;
use App\Support\AfterCommitCacheInvalidation;
use App\Support\DatabaseCapabilities;
use App\Support\RoknLocale;
use App\Traits\RecordsStaffChanges;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Throwable;

class Setting extends Model
{
    use RecordsStaffChanges;

    public const SEO_DESCRIPTION_MAX_LENGTH = 500;

    private const DERIVED_CACHE_KEYS = [
        'auth-methods:dynamic:v2',
        'packages:direct-discount:v2',
        'public-packages:v2',
        'wallet:public-settings:v2',
    ];

    private const RUNTIME_CONFIG_CACHE_PREFIX = 'settings:runtime-config:v1:';

    /**
     * Bounded even though every Eloquent write invalidates it: a reader that
     * loaded the old row just before a save's after-commit forget could
     * otherwise republish the stale projection indefinitely.
     */
    private const RUNTIME_CONFIG_TTL_SECONDS = 600;

    private const DEFAULT_COIN_RULES_AR = "استخدم عملات ركن عند شراء الكورسات والخدمات داخل التطبيق\nتظهر لك القيمة المتاحة قبل تأكيد الشراء";

    private const DEFAULT_COIN_RULES_EN = "Use Rokn Coins for courses and services inside the app\nYou will see the available amount before confirming a purchase";

    protected $fillable = [
        'currency_code',
        'direct_checkout_discount_percent',
        'google_maps_key',
        'contact',
        'device_login_policy',
        'bunny_enabled',
        'bunny_library_id',
        'bunny_cdn_hostname',
        'bunny_storage_zone_name',
        'bunny_api_key_secret',
        'bunny_storage_password_secret',
        'bunny_security_key_secret',
        'android_app_url',
        'ios_app_url',
        'how_to_use_coins_ar',
        'how_to_use_coins_en',
        'rewards_help_ar',
        'rewards_help_en',
        'welcome_bonus_coins',
        'recommended_social_provider',
        'recommended_provider_bonus_coins',
        'recommended_provider_badge_ar',
        'recommended_provider_badge_en',
        'reward_balance_cap',
        'max_reward_contribution_per_course',
        'reward_coin_piastres', 'reward_discount_percent',
        'max_course_promotion_percent',
        'openrouter_usd_to_egp_rate',
        'ai_global_daily_request_limit',
        'ai_global_daily_token_budget',
        'ai_global_monthly_token_budget',
        'ai_plan_policy',
    ];

    /** @var array */
    protected $casts = [
        'direct_checkout_discount_percent' => 'decimal:2',
        'bunny_enabled' => 'boolean',
        'bunny_api_key_secret' => 'encrypted',
        'bunny_storage_password_secret' => 'encrypted',
        'bunny_security_key_secret' => 'encrypted',
        'welcome_bonus_coins' => 'integer',
        'recommended_provider_bonus_coins' => 'integer',
        'reward_balance_cap' => 'integer',
        'max_reward_contribution_per_course' => 'integer',
        'max_course_promotion_percent' => 'integer',
        'openrouter_usd_to_egp_rate' => 'decimal:4',
        'ai_global_daily_request_limit' => 'integer',
        'ai_global_daily_token_budget' => 'integer',
        'ai_global_monthly_token_budget' => 'integer',
        'ai_plan_policy' => 'array',
    ];

    protected $hidden = [
        'bunny_api_key',
        'bunny_storage_password',
        'bunny_api_key_secret',
        'bunny_storage_password_secret',
        'bunny_security_key_secret',
    ];

    protected static function booted(): void
    {
        $invalidate = static function (): void {
            PublicAppSettingsService::invalidate();
            self::invalidateDerivedCaches();
        };

        static::saved($invalidate);
        static::deleted($invalidate);
    }

    /**
     * Settings feed several small read caches in otherwise unrelated product
     * areas. Treat them as one projection family: a dashboard save becomes
     * visible to login, wallet, checkout and learning on the same commit.
     */
    private static function invalidateDerivedCaches(): void
    {
        $forget = static function (): void {
            foreach (self::DERIVED_CACHE_KEYS as $key) {
                Cache::forget($key);
            }
            Cache::forget(self::runtimeConfigCacheKey());
        };

        AfterCommitCacheInvalidation::run($forget, static fn (Throwable $exception) => report($exception));
    }

    /**
     * The `settings.*` config projection the HTTP kernel loads on every
     * request. Cached like spatie/laravel-settings: read through the
     * application cache, forgotten by the model's saved/deleted events and
     * namespaced by the schema cache version so migrations that write the
     * settings table directly are never masked by an older projection.
     *
     * @return array<string, mixed>
     */
    public static function runtimeConfig(): array
    {
        try {
            $key = self::runtimeConfigCacheKey();
            $cached = Cache::get($key);
            if (is_array($cached)) {
                return $cached;
            }
        } catch (Throwable $exception) {
            report($exception);

            return self::loadRuntimeConfig() ?? [];
        }

        $config = self::loadRuntimeConfig();
        if ($config === null) {
            // Fresh install or code ahead of its migration: never cache.
            return [];
        }

        try {
            Cache::put($key, $config, self::RUNTIME_CONFIG_TTL_SECONDS);
        } catch (Throwable $exception) {
            report($exception);
        }

        return $config;
    }

    private static function runtimeConfigCacheKey(): string
    {
        return self::RUNTIME_CONFIG_CACHE_PREFIX.DatabaseCapabilities::cacheVersion();
    }

    /** @return array<string, mixed>|null null when the table is not migrated yet */
    private static function loadRuntimeConfig(): ?array
    {
        if (! DatabaseCapabilities::hasTable('settings')) {
            return null;
        }

        return self::query()->first()?->toArray() ?? [];
    }

    /**
     * Legacy plaintext credentials are migration inputs only. Returning null
     * prevents any runtime service from silently falling back to them while
     * the migration command can still inspect getRawOriginal().
     */
    public function getBunnyApiKeyAttribute(): ?string
    {
        return null;
    }

    public function getBunnyStoragePasswordAttribute(): ?string
    {
        return null;
    }

    /**
     * Returns how_to_use_coins in the request locale language.
     */
    public function getHowToUseCoinsAttribute(): ?string
    {
        $arabic = trim((string) ($this->attributes['how_to_use_coins_ar'] ?? ''));
        $english = trim((string) ($this->attributes['how_to_use_coins_en'] ?? ''));

        if (! RoknLocale::isArabic()) {
            return $english !== '' ? $english : ($arabic !== '' ? $arabic : self::DEFAULT_COIN_RULES_EN);
        }

        return $arabic !== '' ? $arabic : ($english !== '' ? $english : self::DEFAULT_COIN_RULES_AR);
    }

    public function getRewardsHelpAttribute(): string
    {
        $locale = RoknLocale::isArabic() ? 'ar' : 'en';
        $text = trim((string) ($this->attributes["rewards_help_{$locale}"] ?? ''));

        return $text !== '' ? $text : self::defaultRewardsHelp($locale);
    }

    public static function defaultRewardsHelp(string $locale): string
    {
        return $locale === 'ar'
            ? "اكسب عملات من المهام واستخدمها للحصول على خصم على اشتراك الكورس\nقيمة الخصم والمبلغ المطلوب يظهران لك قبل الدفع"
            : "Earn coins from tasks and use them for a discount on a course subscription\nYour discount and the amount due are shown before payment";
    }

    /**
     * Check if Bunny.net integration is enabled and configured
     */
    public function isBunnyConfigured(): bool
    {
        return $this->bunny_enabled
            && ! empty(config('bunny.stream_api_key') ?: $this->bunny_api_key_secret)
            && ! empty(config('bunny.library_id') ?: $this->bunny_library_id);
    }
}
