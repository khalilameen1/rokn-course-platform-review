<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class InternalSignal extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_HANDLED = 'handled';

    public const STATUS_FAILED = 'failed';

    public const WORKER_TIMEOUT_SECONDS = 150;

    public static function leaseCutoff(): \Illuminate\Support\Carbon
    {
        return now()->subSeconds(self::WORKER_TIMEOUT_SECONDS + 30);
    }

    public const MAX_ATTEMPTS = 12;

    public const OPERATIONAL_ALERT_EMAIL = 'operational_incident.alert_admin';

    public const ADMIN_MFA_RESET = 'admin.mfa_reset';

    public const ADMIN_PASSWORD_RESET = 'admin.password_reset';

    public function scopeAvailableBy(\Illuminate\Database\Eloquent\Builder $query, \DateTimeInterface $cutoff): void
    {
        $query->where(fn ($due) => $due->whereNull('available_at')->orWhere('available_at', '<=', $cutoff));
    }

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
}
