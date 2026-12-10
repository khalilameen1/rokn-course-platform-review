<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AdminNotification;
use App\Models\Course;
use App\Models\StudentNotification;
use App\Models\User;
use App\Support\NotificationAudience;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

final class NotificationDeliveryPolicy
{
    private const MARKETING_TYPES = [
        'admin_broadcast',
        'course_promotion',
        'course_recommendation',
        'new_course',
        'coin_offer',
    ];

    private const LEARNING_TYPES = [
        'learning_nudge',
        'learning_reminder',
        'streak_reminder',
        'continue_course',
    ];

    /** @return array{updates: string, learning: string, offers: string} */
    public static function pushChannels(): array
    {
        return config('learner_contracts.notification_channels');
    }

    public static function pushChannelFor(string $type): string
    {
        $channels = self::pushChannels();

        return $channels[self::isMarketing($type) ? 'offers'
            : (self::isLearningReminder($type) ? 'learning' : 'updates')];
    }

    public static function isCourseReadyForCampaign(Course $course): bool
    {
        return ! $course->is_coming_soon
            && (bool) (app(CoursePublishingService::class)->audit($course)['ready'] ?? false);
    }

    public static function allowsHiddenCourse(string $audience, bool $individual): bool
    {
        return $individual || $audience === NotificationAudience::ENROLLED;
    }

    public static function isMarketing(string $type): bool
    {
        return in_array($type, self::MARKETING_TYPES, true);
    }

    /** @return array<int,string> */
    public static function marketingTypes(): array
    {
        return self::MARKETING_TYPES;
    }

    public static function isLearningReminder(string $type): bool
    {
        return in_array($type, self::LEARNING_TYPES, true);
    }

    public static function defaultCooldownHours(string $type): int
    {
        if (self::isMarketing($type)) {
            return 72;
        }
        if (self::isLearningReminder($type)) {
            return 24;
        }

        return 0;
    }

    public static function cooldownHours(string $type): int
    {
        $configured = AdminNotification::query()
            ->where('system_key', $type)
            ->value('cooldown_hours');

        return $configured === null
            ? self::defaultCooldownHours($type)
            : max(0, (int) $configured);
    }

    /** @return array<int,string> */
    public static function frequencyFamily(string $type): array
    {
        if (self::isMarketing($type)) {
            return self::MARKETING_TYPES;
        }
        if (self::isLearningReminder($type)) {
            return self::LEARNING_TYPES;
        }

        return [$type];
    }

    /** @return array<int,string> */
    public static function cooldownFamily(string $type): array
    {
        return match ($type) {
            'new_course_lesson', 'course_update' => [
                'new_course_lesson',
                'course_update',
            ],
            'learning_nudge', 'continue_course' => [
                'learning_nudge',
                'continue_course',
            ],
            default => self::frequencyFamily($type),
        };
    }

    /** Marketing and retention pushes wait for the shared quiet window to end. */
    public static function nextAllowedAt(string $type, ?\DateTimeInterface $requested = null): Carbon
    {
        $time = $requested
            ? Carbon::instance($requested)->setTimezone(\App\Support\BusinessClock::timezoneName())
            : now(\App\Support\BusinessClock::timezoneName());
        if (! self::isMarketing($type) && ! self::isLearningReminder($type)) {
            return $time->utc();
        }
        $hour = (int) $time->format('G');
        if ($hour >= 22) {
            return $time->copy()->addDay()->startOfDay()->addHours(9)->utc();
        }
        if ($hour < 9) {
            return $time->copy()->startOfDay()->addHours(9)->utc();
        }

        return $time->utc();
    }

    /** @return array<string,bool> */
    private static function recipientFlags(bool $push, bool $marketing): array
    {
        $flags = ['active' => true];
        if ($push) {
            $flags['notifications_status'] = true;
        }
        if ($marketing) {
            $flags['marketing_notifications_enabled'] = true;
        }

        return $flags;
    }

    /** @return Builder<User> */
    public static function eligibleInboxRecipients(string $type): Builder
    {
        return User::query()->students()->where(self::recipientFlags(false, self::isMarketing($type)));
    }

    /** @return Builder<User> */
    public static function eligiblePushRecipients(string $type): Builder
    {
        return User::query()->students()->where(self::recipientFlags(true, self::isMarketing($type)));
    }

    public static function pushWindowStart(): Carbon
    {
        return now()->subDays(7);
    }

    /** @return Builder<StudentNotification> */
    public static function eligiblePushNotifications(): Builder
    {
        return self::withPushEligibility(StudentNotification::query());
    }

    public static function withPushEligibility(Builder $query): Builder
    {
        return $query->whereHas('user', fn ($users) => $users->scopes('students')->where(self::recipientFlags(true, false)))
            ->where(fn ($query) => $query->whereNotIn('notification_type', self::marketingTypes())
                ->orWhereHas('user', fn ($users) => $users->where(self::recipientFlags(true, true))));
    }

    private static function allows(User $user, string $type, bool $push): bool
    {
        if (strtolower(trim((string) $user->role)) !== 'client') {
            return false;
        }
        foreach (self::recipientFlags($push, self::isMarketing($type)) as $field => $required) {
            if ((bool) $user->getAttribute($field) !== $required) {
                return false;
            }
        }

        return true;
    }

    public static function allowsInbox(User $user, string $type): bool
    {
        return self::allows($user, $type, false);
    }

    public static function allowsPush(User $user, string $type): bool
    {
        return self::allows($user, $type, true);
    }
}
