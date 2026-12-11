<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\RecordsStaffChanges;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class PlaybackSession extends Model
{
    use RecordsStaffChanges;

    private const MAX_AGE_HOURS = 12;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id', 'user_id', 'lesson_id', 'course_section_id', 'last_sequence',
        'last_position_seconds', 'duration_seconds', 'started_at',
        'last_heartbeat_at', 'ended_at', 'event_type', 'end_reason',
        'source_protocol', 'effective_quality', 'source_host', 'playback_rate',
        'recovery_count', 'last_error_code', 'diagnostics', 'client_name',
        'app_version', 'os_family', 'os_version', 'connection_type',
        'client_capabilities', 'playback_reason', 'source_expires_at',
        'started_playing_at', 'startup_latency_ms', 'buffer_count',
        'buffer_duration_ms', 'effective_bitrate_kbps', 'metrics_rolled_up_at',
    ];

    protected $casts = [
        'last_sequence' => 'integer',
        'last_position_seconds' => 'integer',
        'last_resume_observed_at_ms' => 'integer',
        'duration_seconds' => 'integer',
        'playback_rate' => 'float',
        'recovery_count' => 'integer',
        'startup_latency_ms' => 'integer',
        'buffer_count' => 'integer',
        'buffer_duration_ms' => 'integer',
        'effective_bitrate_kbps' => 'integer',
        'diagnostics' => 'array',
        'client_capabilities' => 'array',
        'started_at' => 'datetime',
        'started_playing_at' => 'datetime',
        'last_heartbeat_at' => 'datetime',
        'ended_at' => 'datetime',
        'source_expires_at' => 'datetime',
        'metrics_rolled_up_at' => 'datetime',
    ];

    public static function staleAfterMinutes(?int $overrideMinutes = null): int
    {
        return max(2, min(120, $overrideMinutes ?? (int) config('playback.stale_after_minutes', 10)));
    }

    public static function idleCutoff(?CarbonInterface $at = null, ?int $overrideMinutes = null): CarbonInterface
    {
        return ($at ?? now())->copy()->subMinutes(self::staleAfterMinutes($overrideMinutes));
    }

    /** @param Builder<self> $query @return Builder<self> */
    public function scopeOpenWithRecentHeartbeat(Builder $query, CarbonInterface $cutoff): Builder
    {
        return $query->whereNull('ended_at')->where('last_heartbeat_at', '>', $cutoff);
    }

    /** @param Builder<self> $query @return Builder<self> */
    public function scopeOpenAtIdleCutoff(Builder $query, CarbonInterface $cutoff, bool $includeUnreported = false): Builder
    {
        return $query->whereNull('ended_at')->where(function (Builder $idle) use ($cutoff, $includeUnreported): void {
            $idle->where('last_heartbeat_at', '<=', $cutoff);
            if ($includeUnreported) {
                // A preload that never reported still needs to be closed by maintenance.
                $idle->orWhere(fn (Builder $unused) => $unused->whereNull('last_heartbeat_at')->where('started_at', '<=', $cutoff));
            }
        });
    }

    public function expiresAt(): CarbonInterface
    {
        return $this->started_at->copy()->addHours(self::MAX_AGE_HOURS);
    }

    public function hasExpired(?CarbonInterface $at = null): bool
    {
        return $this->expiresAt()->lt($at ?? now());
    }

    /** @param Builder<self> $query @return Builder<self> */
    public function scopeWithinLifetime(Builder $query, ?CarbonInterface $at = null): Builder
    {
        // Equality stays valid, matching heartbeat admission and manifest renewal.
        return $query->where('started_at', '>=', ($at ?? now())->copy()->subHours(self::MAX_AGE_HOURS));
    }

}
