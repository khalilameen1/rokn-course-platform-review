<?php

namespace App\Http\Resources;

use App\Models\Course;
use App\Models\Level;
use App\Services\FinancialEntitlementHoldReadService;
use App\Services\PortfolioShareIdentityService;
use App\Services\WalletService;
use App\Support\LearningReminderSchedule;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Str;

class StudentProfileResource extends JsonResource
{
    private bool $includeEarnedBadges = false;

    public function withEarnedBadges(): static
    {
        $this->includeEarnedBadges = true;

        return $this;
    }

    /**
     * @param  Request  $request
     * @return array
     */
    public function toArray($request)
    {
        $wallet = app(WalletService::class)->balances($this->resource);

        $sessionToken = $request->attributes->get('rokn_api_token');
        $sessionSocialProvider = strtolower(trim((string) ($sessionToken?->auth_provider ?? '')));

        return [
            'id' => (int) $this->id,
            'name' => (string) $this->name,
            'phone' => $this->phone !== null ? (string) $this->phone : null,
            'wallet_coins' => (float) $wallet['total'],
            'wallet_purchased_coins' => $wallet['paid'],
            'wallet_reward_coins' => $wallet['reward'],
            'profile_image' => $this->profile_image_url,
            'profile_revision' => (int) $this->profile_revision,
            'job_title' => $this->job_title,
            // Registration and portfolio writes create the unlisted slug; a
            // missing or legacy alias is not exposed rather than repaired here.
            'portfolio_slug' => $this->presentablePortfolioSlug($this->portfolio_slug),
            'portfolio_headline' => $this->portfolio_headline,
            'portfolio_url' => $this->profile_deeplink,
            'email' => $this->publicEmail(),
            'gender' => (string) $this->gender,
            'birthday' => (string) $this->birthday,
            'role' => (string) $this->role,
            'device_os' => $this->device_os,
            'notifications_status' => $this->notifications_status,
            'learning_reminder_hour' => LearningReminderSchedule::hour($this->learning_reminder_hour),
            'learning_reminder_timezone' => LearningReminderSchedule::timezone($this->learning_reminder_timezone),
            'preferred_locale' => $this->preferred_locale ?: 'ar',
            'watch_history_enabled' => (bool) $this->watch_history_enabled,
            'marketing_notifications_enabled' => (bool) $this->marketing_notifications_enabled,
            'video_quality_preference' => (string) ($this->video_quality_preference ?: 'auto'),
            'playback_speed' => (float) ($this->playback_speed ?: 1),
            'active' => (bool) $this->active,
            // Keep reauthentication tied to the provider which minted this
            // bearer. A linked account's other session may use another one.
            'social_provider' => $sessionSocialProvider,
            'phone_verified' => ! is_null($this->phone_verified_at),
            'phone_verified_at' => $this->phone_verified_at,
            'earned_badges' => $this->when(
                $this->includeEarnedBadges,
                fn () => $this->getEarnedBadgesSafely()
            ),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }

    private function publicEmail(): ?string
    {
        $email = Str::lower(trim((string) $this->email));
        if (
            $email === ''
            || Str::endsWith($email, '@placeholder.com')
            || Str::endsWith($email, '@accounts.rokn.app')
        ) {
            return null;
        }

        return $email;
    }

    protected function getEarnedBadgesSafely()
    {
        $this->resource->loadMissing('earnedLevels:id,name_ar,name_en,badge_image,order');
        $levels = $this->earnedLevels ?? new EloquentCollection;
        $courseIds = $levels->pluck('pivot.course_id')->filter()->unique()->values();
        $heldCourseIds = app(FinancialEntitlementHoldReadService::class)
            ->courseIdsHeldForCurrentEnrollment((int) $this->resource->getKey(), $courseIds);
        $courses = Course::query()
            ->whereIn('id', $courseIds)
            ->whereNotIn('id', $heldCourseIds)
            ->get(['id', 'name_ar', 'name_en', 'badge_track'])
            ->keyBy('id');

        $visibleLevels = $levels->filter(function ($level) use ($courses) {
            $course = $courses->get($level->pivot->course_id);

            return $course
                && $course->hasBadgeTrack();
        });
        $visibleLevels->filter(fn (Level $level): bool => ! $level->badge_image)->loadMissing('photo');

        return $visibleLevels
            ->map(function ($level) use ($courses) {
                $course = $courses->get($level->pivot->course_id);

                return [
                    'id' => $level->pivot->id ?: $level->id.'-'.$level->pivot->course_id,
                    'level_id' => $level->id,
                    'name_ar' => $level->name_ar,
                    'name_en' => $level->name_en,
                    'badge_image' => $level->badge_image_url,
                    'order' => (int) $level->order,
                    'course_id' => $level->pivot->course_id,
                    'course_name_ar' => $course?->name_ar,
                    'course_name_en' => $course?->name_en,
                    'track' => $course?->badge_track,
                    'earned_at' => $level->pivot->earned_at,
                ];
            })->values();
    }

    /** Only a valid unlisted share slug is a portfolio link; anything else reads as none. */
    private function presentablePortfolioSlug(mixed $slug): ?string
    {
        $slug = trim((string) $slug);

        return app(PortfolioShareIdentityService::class)->isValidUnlistedSlug($slug) ? $slug : null;
    }
}
