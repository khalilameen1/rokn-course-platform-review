<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Monolog\Level;

final class OperationalIncident extends Model
{
    public const STATUS_OPEN = 'open';

    public const STATUS_RESOLVED = 'resolved';

    public const SEVERITY_CRITICAL = 'critical';

    public const SEVERITY_WARNING = 'warning';

    public static function severityRank(string $severity): int
    {
        return match ($severity) {
            self::SEVERITY_CRITICAL => Level::Critical->value,
            self::SEVERITY_WARNING => Level::Warning->value,
            default => 0,
        };
    }

    public function severityLabel(): string
    {
        return $this->severity === self::SEVERITY_CRITICAL ? 'حرج' : 'تنبيه';
    }

    /** @param Builder<self> $query @return Builder<self> */
    public function scopeCriticalFirst(Builder $query): Builder
    {
        return $query->orderByRaw('CASE WHEN severity = ? THEN 0 ELSE 1 END', [self::SEVERITY_CRITICAL]);
    }

    protected $fillable = [
        'code', 'category', 'severity', 'status', 'summary', 'affected_count',
        'occurrence_count', 'metadata', 'first_seen_at', 'last_seen_at',
        'last_alerted_at', 'resolved_at',
    ];

    protected $casts = [
        'affected_count' => 'integer',
        'occurrence_count' => 'integer',
        'metadata' => 'array',
        'first_seen_at' => 'datetime',
        'last_seen_at' => 'datetime',
        'last_alerted_at' => 'datetime',
        'resolved_at' => 'datetime',
    ];
}
