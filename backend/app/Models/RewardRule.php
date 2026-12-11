<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\AfterCommitCacheInvalidation;
use App\Support\DatabaseCapabilities;
use App\Traits\RecordsStaffChanges;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Throwable;

final class RewardRule extends Model
{
    use RecordsStaffChanges;

    /** @return array<string,int|null> */
    public function rewardSnapshot(): array
    {
        return [
            'rule_id' => (int) $this->id,
            'coins_amount' => max(0, (int) $this->coins_amount),
            'interval_count' => max(1, (int) $this->interval_count),
            'daily_cap' => $this->daily_cap === null ? null : max(0, (int) $this->daily_cap),
            'rolling_30_day_cap' => max(
                0,
                (int) ($this->rolling_30_day_cap ?? $this->coins_amount)
            ),
        ];
    }

    public const INTERVAL_EVENTS = ['streak_milestone', 'study_session'];

    public const CAPPED_EVENTS = ['daily_checkin', 'streak_milestone', 'study_session', 'course_completed'];

    public const MAX_COINS = 1000000;

    public const MAX_INTERVAL_COUNT = 1440;

    public const DEFAULT_SORT_ORDER = 100;

    public const MAX_SORT_ORDER = 10000;

    public const MIN_STREAK_DAYS = 2;

    public const EVENTS = [
        'welcome_bonus' => 'أول تسجيل موثّق',
        'daily_checkin' => 'فتح التطبيق يوميًا',
        'streak_milestone' => 'اكتمال مدة استمرارية',
        'study_session' => 'إكمال مدة دراسة مؤهلة',
        'first_project_passed' => 'أول مشروع ناجح بعد المراجعة',
        'course_completed' => 'إنهاء كورس',
    ];

    protected $fillable = [
        'event_key', 'title_ar', 'title_en', 'coins_amount', 'interval_count',
        'daily_cap', 'rolling_30_day_cap', 'is_active', 'sort_order',
    ];

    protected $casts = [
        'coins_amount' => 'integer',
        'interval_count' => 'integer',
        'daily_cap' => 'integer',
        'rolling_30_day_cap' => 'integer',
        'is_active' => 'boolean',
        'sort_order' => 'integer',
    ];

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public static function activeFor(string $event): ?self
    {
        if (! DatabaseCapabilities::hasTable('reward_rules')) {
            return null;
        }

        $load = fn () => self::query()->active()->where('event_key', $event)->first();
        try {
            return Cache::remember('reward-rule:active:v2:'.$event, 30, $load);
        } catch (Throwable $exception) {
            report($exception);

            return $load();
        }
    }

    public static function streakIntervalDays(?int $interval): int
    {
        return max(self::MIN_STREAK_DAYS, $interval ?? 7);
    }

    /** @return array{interval_days: int, days_until: int, reached: bool} */
    public static function streakMilestone(int $days, ?int $configuredInterval): array
    {
        $interval = self::streakIntervalDays($configuredInterval);
        $daysIntoInterval = $days % $interval;

        return [
            'interval_days' => $interval,
            'days_until' => $interval - $daysIntoInterval,
            'reached' => $days > 0 && $daysIntoInterval === 0,
        ];
    }

    public static function configuredAmount(string $event): int
    {
        return max(0, (int) (self::activeFor($event)?->coins_amount ?? 0));
    }

    protected static function booted(): void
    {
        $forget = static function (RewardRule $rule): void {
            $events = array_values(array_unique(array_filter([
                trim((string) $rule->event_key),
                trim((string) $rule->getRawOriginal('event_key')),
            ])));
            $invalidate = static function () use ($events): void {
                foreach ($events as $event) {
                    Cache::forget('reward-rule:active:v2:'.$event);
                }
                if (in_array('welcome_bonus', $events, true)) {
                    Cache::forget('auth-methods:dynamic:v2');
                }
            };

            AfterCommitCacheInvalidation::run($invalidate, static fn (Throwable $exception) => report($exception));
        };
        self::saved($forget);
        self::deleted($forget);
    }
}
