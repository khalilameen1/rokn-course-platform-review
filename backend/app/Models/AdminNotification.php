<?php

namespace App\Models;

use App\Support\NotificationImage;

use App\Traits\HasPhoto;
use App\Traits\HasTranslate;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;

/**
 * Columns added through the engagement migration's addColumn helper.
 *
 * @property bool $is_active
 * @property string $surface
 * @property string|null $system_key
 * @property int $cooldown_hours
 * @property int $priority
 * @property bool $is_dismissible
 * @property string|null $action_label_ar
 * @property string|null $action_label_en
 * @property string|null $secondary_action_label_ar
 * @property string|null $secondary_action_label_en
 * @property \Illuminate\Support\Carbon|null $starts_at
 * @property \Illuminate\Support\Carbon|null $ends_at
 */
class AdminNotification extends Model
{
    use HasPhoto, HasTranslate;

    public const CAMPAIGN_POLICY_KEYS = ['course_promotion', 'continue_course'];

    public const MAX_PRIORITY = 1000;
    public const MAX_COOLDOWN_HOURS = 8760;

    public const SURFACES = [
        'guest_prompt' => 'قبل تسجيل الدخول',
        'transactional' => 'بعد إجراء مؤكد',
        'retention' => 'الاحتفاظ والعودة',
        'announcement' => 'جديد ومقترحات',
    ];

    public const SYSTEM_KEYS = [
        'guest_registration_prompt',
        'welcome_bonus_received',
        'coin_offer',
        'learning_nudge',
        'course_enrolled',
        'institutional_grant',
        'package_purchased',
        'coins_claimed',
        'whatsapp_connected',
        'course_completed',
        'certificate_ready',
        'project_update',
        'new_course_lesson',
        'course_update',
        'course_promotion',
        'new_course',
        'continue_course',
        'support_case_update',
    ];

    /** Campaigns own their copy and schedule; these rows only configure recipient cooldown. */
    public function isCampaignPolicy(): bool
    {
        return in_array($this->system_key, self::CAMPAIGN_POLICY_KEYS, true);
    }

    /** @param Builder<static> $query @return Builder<static> */
    public function scopeWithActivationControl(Builder $query): Builder
    {
        return $query->where(fn (Builder $query): Builder => $query
            ->whereNull('system_key')->orWhereNotIn('system_key', self::CAMPAIGN_POLICY_KEYS));
    }

    public function isSystemTemplate(): bool
    {
        return in_array((string) $this->system_key, self::SYSTEM_KEYS, true);
    }

    /** Approved installation-once welcome flow, not a recurring campaign. */
    public static function presentationOverrides(?string $systemKey): array
    {
        return $systemKey === 'guest_registration_prompt' ? [
            'surface' => 'guest_prompt',
            'is_dismissible' => true,
            'cooldown_hours' => 0,
            'priority' => 10,
            // Login is a journey action owned by the app, not a content URL.
            'link' => null,
        ] : [];
    }

    public function getPublicImageUrlAttribute(): ?string
    {
        return NotificationImage::url($this->image);
    }

    protected $fillable = [
        'system_key',
        'surface',
        'title_ar',
        'title_en',
        'description_ar',
        'description_en',
        'action_label_ar',
        'action_label_en',
        'secondary_action_label_ar',
        'secondary_action_label_en',
        'link',
        'is_active',
        'is_dismissible',
        'priority',
        'cooldown_hours',
        'starts_at',
        'ends_at',
        'authoring_request_id',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'is_dismissible' => 'boolean',
        'priority' => 'integer',
        'cooldown_hours' => 'integer',
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
    ];

    public function scopeAvailable($query)
    {
        return $query->where('is_active', true)
            ->where(function ($active): void {
                $active->whereNull('starts_at')->orWhere('starts_at', '<=', now());
            })
            ->where(function ($active): void {
                $active->whereNull('ends_at')->orWhere('ends_at', '>', now());
            });
    }
}
