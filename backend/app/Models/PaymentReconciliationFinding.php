<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\RecordsStaffChanges;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentReconciliationFinding extends Model
{
    use RecordsStaffChanges;

    public const MIN_NOTE_LENGTH = 3;

    public const MAX_NOTE_LENGTH = 2000;

    public const STATE_OPEN = 'open';

    public const STATE_RESOLVED = 'resolved';

    public const STATE_IGNORED = 'ignored';

    public const KIND_REVERSAL_REFERENCE_MISMATCH = 'provider_reversal_reference_mismatch';

    public const REVIEW_TARGETS = [
        'resolve' => self::STATE_RESOLVED,
        'ignore' => self::STATE_IGNORED,
        'reopen' => self::STATE_OPEN,
    ];

    protected $fillable = [
        'provider',
        'order_id',
        'order_ref',
        'fingerprint',
        'kind',
        'local_status',
        'local_financial_status',
        'provider_status',
        'provider_transaction_id',
        'state',
        'attempts',
        'first_seen_at',
        'last_seen_at',
        'resolved_at',
        'resolved_by',
        'resolution_note',
        'evidence',
    ];

    protected $casts = [
        'order_id' => 'integer',
        'attempts' => 'integer',
        'first_seen_at' => 'datetime',
        'last_seen_at' => 'datetime',
        'resolved_at' => 'datetime',
        'resolved_by' => 'integer',
        'evidence' => 'array',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    public function canTransitionTo(string $state): bool
    {
        return match ($state) {
            self::STATE_RESOLVED, self::STATE_IGNORED => $this->state === self::STATE_OPEN,
            self::STATE_OPEN => in_array($this->state, [self::STATE_RESOLVED, self::STATE_IGNORED], true),
            default => false,
        };
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->where('state', self::STATE_OPEN);
    }
}
