<?php

namespace App\Models;

use App\Services\PortfolioModerationService;
use App\Services\PortfolioReviewReadService;
use App\Support\PublicDiskUrl;
use App\Traits\HasApiTokens;
use App\Traits\HasPhoto;
use App\Traits\InvalidatesCourseCatalogue;
use App\Traits\RecordsStaffChanges;
use App\Traits\ResolvesLocalizedAttributes;
use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasName;
use Filament\Panel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Fortify\TwoFactorAuthenticatable;

/** @property string $role */
class User extends Authenticatable implements FilamentUser, HasName
{
    use HasApiTokens, HasPhoto, InvalidatesCourseCatalogue, Notifiable, ResolvesLocalizedAttributes, SoftDeletes, TwoFactorAuthenticatable;
    use RecordsStaffChanges;

    /** @param Builder<User> $query */
    public function scopeVisibleCourseTeacher(Builder $query): void
    {
        $query->where('active', true)->whereIn('role', ['teacher', 'admin']);
    }

    public function getFilamentName(): string
    {
        return trim((string) ($this->name ?: $this->email)) ?: 'فريق رُكن';
    }

    public function canAccessPanel(Panel $panel): bool
    {
        return $panel->getId() === 'operations' && $this->active && $this->isDashboardStaff();
    }

    public function isDashboardStaff(): bool
    {
        return in_array(strtolower((string) $this->role), ['admin', 'moderator'], true);
    }

    /** @return HasOne<StaffMember, $this> */
    public function staffMember(): HasOne
    {
        return $this->hasOne(StaffMember::class);
    }

    protected static function booted(): void
    {
        static::updating(function (User $user): void {
            if ($user->getRawOriginal('portfolio_slug') && $user->isDirty(PortfolioReviewReadService::PROFILE_FIELDS)) {
                PortfolioModerationService::preserveLegacyPublication((int) $user->id);
            }
        });
        static::updated(function (User $user): void {
            if (($user->portfolio_slug || $user->getRawOriginal('portfolio_slug'))
                && $user->wasChanged(PortfolioReviewReadService::PROFILE_FIELDS)) {
                PortfolioModerationService::invalidate((int) $user->id);
                // Only copy review metadata: refreshing the whole model here
                // would erase change tracking used by other model listeners.
                $review = static::query()->whereKey($user->id)->first([
                    'portfolio_sharing_status', 'portfolio_sharing_revision',
                    'portfolio_approved_hash', 'portfolio_sharing_rejection_reason',
                ]);
                foreach ($review->getAttributes() as $key => $value) {
                    $user->setAttribute($key, $value);
                    $user->syncOriginalAttribute($key);
                }
            }
        });
    }

    /**
     * Catalogue rows embed instructor identity. Student/profile/session writes
     * are far more frequent and must not churn every cached home page.
     */
    public function shouldInvalidateCourseCatalogue(): bool
    {
        $currentRole = strtolower((string) $this->role);
        $originalRole = strtolower((string) $this->getRawOriginal('role'));
        $isCatalogueTeacher = in_array($currentRole, ['teacher', 'admin'], true)
            || in_array($originalRole, ['teacher', 'admin'], true);

        // Public cards count enrollments whose owner still exists and has the
        // learner role. Deleting/restoring a learner, or moving an account
        // into/out of that role, changes the count even though ordinary
        // learner profile writes must never churn the global catalogue cache.
        if (! $isCatalogueTeacher) {
            return ! $this->exists || $this->wasChanged(['role', 'deleted_at']);
        }

        if (! $this->exists || $this->wasRecentlyCreated) {
            return true;
        }

        return $this->wasChanged([
            'name',
            'name_ar',
            'name_en',
            'job_title',
            'bio',
            'bio_ar',
            'bio_en',
            'profile_image',
            'role',
            'active',
            'deleted_at',
        ]);
    }

    public function whatsappConnection(): HasOne
    {
        return $this->hasOne(UserWhatsAppConnection::class);
    }

    /** @var list<string> */
    protected $fillable = [
        'name', 'email', 'password', 'phone', 'gender', 'birthday', 'social_provider', 'social_id',
        'device_os', 'first_name',
        'second_name', 'last_name', 'phone', 'parent_phone', 'parent_job', 'type', 'governorate',
        'profile_image', 'job_title', 'bio',
        'name_ar', 'name_en', 'bio_ar', 'bio_en',
        'notifications_status', 'preferred_locale', 'leaderboard_opt_in', 'last_learning_nudge_at',
        'watch_history_enabled', 'marketing_notifications_enabled',
        'video_quality_preference', 'playback_speed',
        'learning_reminder_hour', 'learning_reminder_timezone',
        'terms_accepted_at', 'privacy_notice_acknowledged_at', 'legal_notice_version',
        'portfolio_slug', 'portfolio_headline', 'portfolio_location',
        'portfolio_skills', 'portfolio_links',
        'authoring_request_id',
    ];

    /**
     * Get the name based on Accept-Language header.
     *
     * @return string|null
     */
    public function getNameAttribute()
    {
        // Check if we're accessing the raw attribute (to avoid infinite loop)
        if (! array_key_exists('name_ar', $this->attributes) && ! array_key_exists('name_en', $this->attributes)) {
            return $this->attributes['name'] ?? null;
        }

        return $this->localizedValue('name_ar', 'name_en', 'name');
    }

    /**
     * Get the bio based on Accept-Language header.
     *
     * @return string|null
     */
    public function getBioAttribute()
    {
        // Check if we're accessing the raw attribute (to avoid infinite loop)
        if (! array_key_exists('bio_ar', $this->attributes) && ! array_key_exists('bio_en', $this->attributes)) {
            return $this->attributes['bio'] ?? null;
        }

        return $this->localizedValue('bio_ar', 'bio_en', 'bio');
    }

    /**
     * Get the profile image URL.
     */
    public function getProfileImageUrlAttribute(): ?string
    {
        $storedProfileUrl = $this->storedProfileImageUrl();

        // The teacher studio owns instructor portraits through HasPhoto so a
        // replacement portrait must supersede an older imported/social value.
        // Learner and social-account edits still own users.profile_image; an
        // old featured relation must never replace their newer avatar.
        if (strtolower((string) $this->role) === 'teacher') {
            return $this->featuredPhotoUrl() ?? $storedProfileUrl;
        }

        return $storedProfileUrl;
    }

    private function storedProfileImageUrl(): ?string
    {
        $raw = trim((string) ($this->attributes['profile_image'] ?? ''));
        if ($raw === '') {
            return null;
        }
        if (filter_var($raw, FILTER_VALIDATE_URL)) {
            return str_starts_with(strtolower($raw), 'https://') ? $raw : null;
        }

        return PublicDiskUrl::from($raw);
    }

    private function featuredPhotoUrl(): ?string
    {
        $photo = $this->relationLoaded('photo')
            ? $this->getRelation('photo')
            : $this->photo()->first();

        return $photo?->assetPath();
    }

    /**
     * Get the profile deep link for mobile app.
     */
    public function getProfileDeeplinkAttribute(): ?string
    {
        return app(PortfolioReviewReadService::class)->publicUrlFor($this);
    }

    /**
     * The attributes that should be hidden for arrays.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password', 'remember_token', 'api_token', 'access_token',
        'two_factor_secret', 'two_factor_recovery_codes', 'two_factor_last_used_step', 'coach_paused',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'active' => 'boolean',
        'coach_paused' => 'boolean',
        'profile_revision' => 'integer',
        'email_verified_at' => 'datetime',
        'portfolio_skills' => 'array',
        'portfolio_links' => 'array',
        'portfolio_sharing_revision' => 'integer',
        'portfolio_reviewed_at' => 'datetime',
        'portfolio_sharing_suspended_at' => 'datetime',
        'watch_history_enabled' => 'boolean',
        'marketing_notifications_enabled' => 'boolean',
        'playback_speed' => 'float',
        'learning_reminder_hour' => 'integer',
        'leaderboard_opt_in' => 'boolean',
        'last_learning_nudge_at' => 'datetime',
        'terms_accepted_at' => 'datetime',
        'privacy_notice_acknowledged_at' => 'datetime',
        'two_factor_confirmed_at' => 'datetime',
        'two_factor_last_used_step' => 'integer',
        'last_dashboard_login_at' => 'datetime',
    ];

    /**
     * The accessors to append to the model's array form.
     *
     * @var list<string>
     */
    protected $appends = [
        'completed_lessons_count',
        'lesson_progress_statistics',
    ];

    /** @return HasMany<UserNote, $this> */
    public function notes(): HasMany
    {
        return $this->hasMany(UserNote::class);
    }

    /** @return HasMany<ProjectSubmission, $this> */
    public function projectSubmissions(): HasMany
    {
        return $this->hasMany(ProjectSubmission::class);
    }

    /** @return HasOne<UserNote, $this> */
    public function latestNote(): HasOne
    {
        return $this->hasOne(UserNote::class)->latestOfMany();
    }

    public function addNote()
    {
        return $this->notes()->create([
            'note' => request('note'),
            'created_by' => auth()->id(),
        ]);
    }

    public function scopeActive(Builder $builder)
    {
        return $builder->where('active', true);
    }

    /** The only learner role used by the mobile product. */
    public function scopeStudents(Builder $builder): Builder
    {
        return $builder->whereRaw('LOWER(role) = ?', ['client']);
    }

    public function isStudent(): bool
    {
        return strtolower((string) $this->role) === 'client';
    }

    public function scopeAdministrators(Builder $builder): Builder
    {
        return $builder->whereRaw('LOWER(role) = ?', ['admin']);
    }

    /**
     * @return HasMany<StudentSectionProgress, $this>
     */
    public function sectionProgress(): HasMany
    {
        return $this->hasMany(StudentSectionProgress::class);
    }

    /** @return HasMany<LessonWatchEvidence, $this> */
    public function lessonWatchEvidence(): HasMany
    {
        return $this->hasMany(LessonWatchEvidence::class);
    }

    /**
     * Get count of lessons user has completed.
     */
    public function getCompletedLessonsCountAttribute()
    {
        return $this->sectionProgress()->completed()->count();
    }

    /**
     * Get the course enrollments for the user.
     */
    public function enrollments(): HasMany
    {
        return $this->hasMany(CourseEnrollment::class);
    }

    /**
     * Get comprehensive lesson progress statistics for the user.
     */
    public function getLessonProgressStatisticsAttribute()
    {
        // Keep this legacy serialization scoped to this user's progress rows.
        // Filtering the shared builder to completed rows also narrowed the
        // denominator. Aggregate both counts together without loading history.
        $counts = $this->sectionProgress()->toBase()
            ->selectRaw('COUNT(*) AS accessed_count, COALESCE(SUM(CASE WHEN is_completed = 1 THEN 1 ELSE 0 END), 0) AS completed_count')
            ->first();
        $accessed = (int) $counts->accessed_count;
        $completed = (int) $counts->completed_count;

        return [
            'total_lessons_accessed' => $accessed,
            'completed_lessons' => $completed,
            'completion_rate' => $accessed > 0 ? round(($completed / $accessed) * 100, 2) : 0,
        ];
    }

    /**
     * @return HasMany<StudentNotification, $this>
     */
    public function studentNotifications(): HasMany
    {
        return $this->hasMany(StudentNotification::class, 'user_id');
    }

    /**
     * Get the count of unread notifications for the user.
     *
     * @return int
     */
    public function unreadNotificationsCount()
    {
        return $this->studentNotifications()->unread()->count();
    }

    /**
     * Get the packages purchased by the user.
     */
    public function purchasedPackages(): BelongsToMany
    {
        return $this->belongsToMany(Package::class, 'package_user')
            ->withPivot('order_id', 'price', 'coins', 'created_at')
            ->withTimestamps();
    }

    /**
     * Check if the user is a premium user (has purchased at least one package).
     */
    public function isPremiumUser(): bool
    {
        return $this->purchasedPackages()->exists();
    }

    /** @return HasMany<PortfolioItem, $this> */
    public function portfolioItems(): HasMany
    {
        return $this->hasMany(PortfolioItem::class);
    }

    /** @return HasMany<UserCoinEarning, $this> */
    public function coinEarnings(): HasMany
    {
        return $this->hasMany(UserCoinEarning::class);
    }

    /** @return HasMany<WalletTransaction, $this> */
    public function walletTransactions(): HasMany
    {
        return $this->hasMany(WalletTransaction::class);
    }

    /** @return HasMany<UserCoinTaskAttempt, $this> */
    public function coinTaskAttempts(): HasMany
    {
        return $this->hasMany(UserCoinTaskAttempt::class);
    }

    /** @return HasMany<UserDeviceToken, $this> */
    public function deviceTokens(): HasMany
    {
        return $this->hasMany(UserDeviceToken::class);
    }

    /** @return HasMany<SocialAccount, $this> */
    public function socialAccounts(): HasMany
    {
        return $this->hasMany(SocialAccount::class);
    }

    /**
     * Get the levels earned by the user.
     */
    public function earnedLevels(): BelongsToMany
    {
        return $this->belongsToMany(Level::class, 'user_level')
            ->withPivot('id', 'earned_at', 'course_id')
            ->withTimestamps();
    }

    /**
     * Check if user has earned a specific level badge.
     *
     * @param  int  $levelId
     * @return bool
     */
    public function hasEarnedLevel($levelId, $courseId = null)
    {
        return $this->earnedLevels()
            ->where('level_id', $levelId)
            ->when($courseId, fn ($query) => $query->wherePivot('course_id', $courseId))
            ->exists();
    }

    /**
     * Award a level badge to the user.
     *
     * @param  int  $levelId
     * @param  int  $courseId
     * @return void
     */
    public function awardLevelBadge($levelId, $courseId)
    {
        if (! $this->hasEarnedLevel($levelId, $courseId)) {
            $this->earnedLevels()->attach($levelId, [
                'earned_at' => now(),
                'course_id' => $courseId,
            ]);
        }
    }

    /**
     * Get the orders for the user.
     */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /**
     * Get orders count for the user.
     */
    public function ordersCount()
    {
        try {
            return $this->orders()->count();
        } catch (\Exception $e) {
            return 0;
        }
    }

    /**
     * Get the courses that the user teaches.
     *
     * @return BelongsToMany<Course, $this>
     */
    public function teachingCourses(): BelongsToMany
    {
        return $this->belongsToMany(Course::class, 'course_teacher', 'teacher_id', 'course_id')
            ->withTimestamps();
    }

    /**
     * Get the interests (classifications) for this user.
     */
    public function interests(): BelongsToMany
    {
        return $this->belongsToMany(Classification::class, 'classification_user')
            ->withTimestamps();
    }
}
