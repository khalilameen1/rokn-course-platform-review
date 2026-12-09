<?php

namespace App\Models;

use App\Traits\RecordsStaffChanges;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string|null $request_fingerprint
 */
class Contact extends Model
{
    use RecordsStaffChanges;

    public const TYPE_ACCOUNT_DELETION = 'account_deletion';

    public const RESOLUTION_PENDING = 'pending';

    public const RESOLUTION_PROCESSING = 'processing';

    public const RESOLUTION_CLOSED = 'closed';

    public const RESOLUTION_FULFILLED = 'fulfilled';

    public const SELF_SERVICE_COMPLETED = 'self_service_completed';

    public const MANUAL_VERIFIED_DELETION = 'manual_verified_deletion';

    public const NO_ACCOUNT_FOUND = 'no_account_found';

    public const NOTE_MAX_LENGTH = 500;

    public const VERIFICATION_NOTE_MIN_LENGTH = 8;

    public const CLOSURE_OUTCOMES = [
        self::SELF_SERVICE_COMPLETED => 'حذف صاحب الحساب حسابه من التطبيق',
        self::NO_ACCOUNT_FOUND => 'لا يوجد حساب مطابق بعد التحقق',
        'duplicate' => 'طلب مكرر',
        'withdrawn' => 'صاحب الطلب تراجع عنه',
    ];

    // Workflow/audit columns are deliberately omitted. Only trusted server
    // code may assign them with forceFill(); public contact payloads cannot.
    protected $fillable = [
        'client_request_id',
        'request_fingerprint',
        'name',
        'email',
        'phone',
        'message',
        'read',
    ];

    protected $casts = [
        'read' => 'boolean',
        'resolved_at' => 'datetime',
        'resolution_metadata' => 'array',
    ];

    /** @return BelongsTo<User, $this> */
    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by')->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function resolvedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_user_id')->withTrashed();
    }

    public function isAccountDeletionRequest(): bool
    {
        return $this->request_type === self::TYPE_ACCOUNT_DELETION
            || str_starts_with((string) $this->message, '[ACCOUNT_DELETION_REQUEST]');
    }

    public function isResolved(): bool
    {
        return in_array($this->resolution_status, [self::RESOLUTION_CLOSED, self::RESOLUTION_FULFILLED], true)
            && $this->resolved_at !== null;
    }

    public function isFulfilled(): bool
    {
        return $this->isResolved() && ($this->resolution_status === self::RESOLUTION_FULFILLED
            || data_get($this->resolution_metadata, 'outcome') === self::MANUAL_VERIFIED_DELETION);
    }

    public function scopeWithResolution(Builder $query, string $status): Builder
    {
        $outcome = 'resolution_metadata->outcome';

        return match ($status) {
            self::RESOLUTION_FULFILLED => $query->where(fn (Builder $matching) => $matching
                ->where('resolution_status', self::RESOLUTION_FULFILLED)
                ->orWhere(fn (Builder $legacy) => $legacy->where('resolution_status', self::RESOLUTION_CLOSED)
                    ->where($outcome, self::MANUAL_VERIFIED_DELETION))),
            self::RESOLUTION_CLOSED => $query->where('resolution_status', self::RESOLUTION_CLOSED)
                ->where(fn (Builder $closed) => $closed->whereNull($outcome)->orWhere($outcome, '!=', self::MANUAL_VERIFIED_DELETION)),
            default => $query->where('resolution_status', $status),
        };
    }

    public function isProcessing(): bool
    {
        return $this->resolution_status === self::RESOLUTION_PROCESSING;
    }
}
