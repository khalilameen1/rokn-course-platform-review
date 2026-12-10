<?php

declare(strict_types=1);

namespace App\Models;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

final class InternalSignal extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_HANDLED = 'handled';

    public const STATUS_FAILED = 'failed';

    public const WORKER_TIMEOUT_SECONDS = 150;

    public const MAX_ATTEMPTS = 12;

    public const OPERATIONAL_ALERT_EMAIL = 'operational_incident.alert_admin';

    public const ADMIN_MFA_RESET = 'admin.mfa_reset';

    public const ADMIN_PASSWORD_RESET = 'admin.password_reset';

    protected $fillable = [
        'signal_key', 'type', 'aggregate_type', 'aggregate_id',
        'payload_fingerprint', 'payload', 'status', 'attempts',
        'available_at', 'dispatched_at', 'locked_at', 'lease_id',
        'handled_at', 'last_error_fingerprint',
    ];

    protected $casts = [
        'payload' => 'array',
        'attempts' => 'integer',
        'available_at' => 'immutable_datetime',
        'dispatched_at' => 'immutable_datetime',
        'locked_at' => 'immutable_datetime',
        'handled_at' => 'immutable_datetime',
    ];

    public function markDispatchedIfStillDue(): void
    {
        // An inline or fast worker can already have scheduled the next attempt.
        self::query()->whereKey($this->getKey())->where('status', self::STATUS_PENDING)
            ->where('attempts', (int) $this->attempts)->where('available_at', $this->available_at)
            ->availableBy(now())->update(['dispatched_at' => now()]);
    }

    public function canBeClaimed(): bool
    {
        if (! in_array($this->status, [self::STATUS_PENDING, self::STATUS_PROCESSING], true)
            || $this->available_at?->isFuture()) {
            return false;
        }

        return $this->status === self::STATUS_PENDING
            || $this->locked_at === null
            || $this->locked_at->lte(self::leaseCutoff());
    }

    /** @param Builder<self> $query */
    public function scopeExpiredProcessingLease(Builder $query, ?DateTimeInterface $cutoff = null): void
    {
        $cutoff ??= self::leaseCutoff();
        $query->where('status', self::STATUS_PROCESSING)
            ->where(fn (Builder $lease) => $lease->whereNull('locked_at')->orWhere('locked_at', '<=', $cutoff));
    }

    public static function leaseCutoff(): Carbon
    {
        return now()->subSeconds(self::WORKER_TIMEOUT_SECONDS + 30);
    }

    public function scopeAvailableBy(Builder $query, DateTimeInterface $cutoff): void
    {
        $query->where(fn ($due) => $due->whereNull('available_at')->orWhere('available_at', '<=', $cutoff));
    }
}
