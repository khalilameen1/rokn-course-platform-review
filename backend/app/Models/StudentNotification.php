<?php

namespace App\Models;

use App\Support\RoknLocale;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class StudentNotification extends Model
{
    private const SKIPPED_PUSH_CODES = [
        'not_push_eligible', 'preference_disabled', 'account_inactive',
        'no_registered_device', 'token_unbound', 'delivery_window_expired',
    ];

    /** Skipped recipients are not provider failures; partial deliveries have their own count. */
    public function scopeFailedPushes(Builder $query): Builder
    {
        return $query->whereNull('push_sent_at')->whereNotNull('push_failed_at')
            ->where(fn (Builder $failure) => $failure->whereNull('push_failure_code')
                ->orWhereNotIn('push_failure_code', self::SKIPPED_PUSH_CODES));
    }

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'student_notifications';

    /** @var list<string> */
    protected $fillable = [
        'user_id',
        'delivery_key',
        'notification_type',
        'notifiable_type',
        'notifiable_id',
        'title_ar',
        'title_en',
        'message_ar',
        'message_en',
        'link',
        'image_url',
        'action_label_ar',
        'action_label_en',
        'is_read',
        'read_at',
        'push_attempted_at',
        'push_attempts',
        'push_sent_at',
        'push_failed_at',
        'push_failure_code',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'is_read' => 'boolean',
        'read_at' => 'datetime',
        'push_attempted_at' => 'datetime',
        'push_attempts' => 'integer',
        'push_sent_at' => 'datetime',
        'push_failed_at' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * Get the notifiable entity (polymorphic).
     */
    public function notifiable(): MorphTo
    {
        return $this->morphTo();
    }

    /** @return BelongsTo<NotificationCampaign, $this> */
    public function campaign(): BelongsTo
    {
        return $this->belongsTo(NotificationCampaign::class, 'delivery_key', 'delivery_key');
    }

    /** @return HasMany<NotificationPushDelivery, $this> */
    public function pushDeliveries(): HasMany
    {
        return $this->hasMany(NotificationPushDelivery::class, 'student_notification_id');
    }

    /** Match the inbox cursor order, including notifications delivered in the same second. */
    public function hasOlderUnreadInInbox(): bool
    {
        return self::where('user_id', $this->user_id)
            ->unread()
            ->whereRowValues(['created_at', 'id'], '<', [$this->getRawOriginal('created_at'), $this->getKey()])
            ->exists();
    }

    /**
     * Scope a query to only include unread notifications.
     *
     * @param  Builder  $query
     * @return Builder
     */
    public function scopeUnread($query)
    {
        return $query->where('is_read', false);
    }

    /**
     * Scope a query to only include read notifications.
     *
     * @param  Builder  $query
     * @return Builder
     */
    public function scopeRead($query)
    {
        return $query->where('is_read', true);
    }

    /**
     * Scope a query to filter by notification type.
     *
     * @param  Builder  $query
     * @param  string  $type
     * @return Builder
     */
    public function scopeByType($query, $type)
    {
        return $query->where('notification_type', $type);
    }

    public static function markAllAsReadForUser(int $userId): int
    {
        return static::query()->where('user_id', $userId)->unread()->update(self::readReceipt());
    }

    /** @return array{is_read: true, read_at: \Illuminate\Support\Carbon} */
    private static function readReceipt(): array
    {
        return ['is_read' => true, 'read_at' => now()];
    }

    /**
     * Mark the notification as read.
     *
     * @return bool
     */
    public function markAsRead()
    {
        if ($this->is_read) {
            return true;
        }

        $receipt = self::readReceipt();
        $updated = static::query()
            ->whereKey($this->getKey())
            ->unread()
            ->update($receipt);
        if ($updated === 1) {
            $this->forceFill($receipt);

            return true;
        }

        // A concurrent tap may have won the conditional update. Reflect its
        // first-read timestamp instead of overwriting it with this request.
        $current = $this->fresh();
        if (! $current) {
            return false;
        }
        $this->setRawAttributes($current->getAttributes(), true);

        return (bool) $this->is_read;
    }

    /**
     * Get the localized title based on current locale.
     *
     * @return string
     */
    public function getLocalizedTitle()
    {
        return RoknLocale::isArabic()
            ? ($this->title_ar ?: $this->title_en)
            : ($this->title_en ?: $this->title_ar);
    }

    /**
     * Get the localized message based on current locale.
     *
     * @return string
     */
    public function getLocalizedMessage()
    {
        return RoknLocale::isArabic()
            ? ($this->message_ar ?: $this->message_en)
            : ($this->message_en ?: $this->message_ar);
    }
}
