<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string|null $playback_session_id
 * @property int|null $last_playback_sequence
 */
class WatchingLog extends Model
{
    use HasFactory;

    // Legacy rows keep their whole-second timestamp and ID fallback.
    public const LATEST_OBSERVATION_ORDER = 'watched_at DESC, resume_observed_at_ms DESC, id DESC';

    protected $fillable = [
        'user_id',
        'lesson_id',
        'lesson_name',
        'course_id',
        'course_section_id',
        'course_name',
        'position_seconds',
        'duration_seconds',
        'playback_session_id',
        'playback_session_started_at',
        'last_playback_sequence',
        'watched_at',
        'resume_observed_at_ms',
        'completed_at',
    ];

    protected $casts = [
        'position_seconds' => 'integer',
        'duration_seconds' => 'integer',
        'playback_session_started_at' => 'datetime',
        'last_playback_sequence' => 'integer',
        'watched_at' => 'datetime',
        'resume_observed_at_ms' => 'integer',
        'completed_at' => 'datetime',
    ];

    /**
     * Displayed playhead progress is independent of verified lesson completion.
     *
     * @return array{duration_seconds: int, progress_percentage: float|null}
     */
    public function resumeTiming(int $position): array
    {
        $providerDuration = max(0, (int) ($this->lesson?->mediaState->duration_seconds ?? 0));
        $duration = $providerDuration > 0
            ? $providerDuration
            : max(0, (int) ($this->duration_seconds ?? 0));

        return [
            'duration_seconds' => $duration,
            'progress_percentage' => $duration > 0
                ? min(100, round(($position / $duration) * 100, 2))
                : null,
        ];
    }

    /** @return array{int, string, int} */
    public function resumeOrder(): array
    {
        return [
            $this->resume_observed_at_ms ?? ($this->watched_at ?? $this->updated_at)?->getTimestampMs() ?? 0,
            (string) $this->playback_session_id,
            $this->last_playback_sequence ?? 0,
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Lesson, $this> */
    public function lesson(): BelongsTo
    {
        return $this->belongsTo(Lesson::class);
    }

    /** @return BelongsTo<Course, $this> */
    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    /** @return BelongsTo<CourseSection, $this> */
    public function courseSection(): BelongsTo
    {
        return $this->belongsTo(CourseSection::class);
    }
}
