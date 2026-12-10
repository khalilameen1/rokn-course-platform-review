<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\InvalidatesCourseCatalogue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class LessonMediaState extends Model
{
    use InvalidatesCourseCatalogue;

    private const QUARANTINED = 'quarantined';

    public const BLOCKING_INTEGRITY_CODES = [
        'missing_secure_source',
        'provider_unreachable',
        'provider_encode_failed',
        'provider_still_processing',
        'signed_manifest_unavailable',
        'manifest_http_error',
        'manifest_invalid',
        'manifest_unreachable',
    ];

    protected $fillable = [
        'lesson_id', 'provider', 'provider_media_id', 'status', 'protocol',
        'duration_seconds', 'available_qualities', 'manifest', 'last_probe_at',
        'last_error_code', 'last_error_message', 'retry_count',
        'integrity_status', 'integrity_issues', 'last_reconciled_at',
        'quarantined_at',
        'probe_generation',
    ];

    protected $casts = [
        'duration_seconds' => 'integer',
        'available_qualities' => 'array',
        'manifest' => 'array',
        'integrity_issues' => 'array',
        'last_probe_at' => 'datetime',
        'last_reconciled_at' => 'datetime',
        'quarantined_at' => 'datetime',
        'retry_count' => 'integer',
        'probe_generation' => 'integer',
    ];

    /** Every provider-media generation owns all of its derived health fields. */
    public static function resetForGeneration(string $providerMediaId, string $status = 'processing'): array
    {
        return [
            'provider' => 'bunny',
            'provider_media_id' => $providerMediaId,
            'status' => $status,
            'protocol' => 'hls',
            'duration_seconds' => null,
            'available_qualities' => ['auto'],
            'manifest' => null,
            'last_probe_at' => null,
            'last_error_code' => null,
            'last_error_message' => null,
            'retry_count' => 0,
            'integrity_status' => 'unknown',
            'integrity_issues' => null,
            'last_reconciled_at' => null,
            'quarantined_at' => null,
        ];
    }

    public function shouldInvalidateCourseCatalogue(): bool
    {
        // Playback only needs to know whether this source has been verified.
        // Rechecking the same healthy source does not change its catalogue data.
        $verificationChanged = ($this->getRawOriginal('last_reconciled_at') === null)
            !== ($this->last_reconciled_at === null);

        return $this->getRawOriginal('id') === null || $verificationChanged || $this->wasChanged([
            'provider_media_id',
            'status',
            'duration_seconds',
            'integrity_status',
            'quarantined_at',
        ]);
    }

    public function matchesLessonSource(Lesson $lesson): bool
    {
        $lessonGuid = strtolower(trim((string) $lesson->bunny_video_id));
        $stateGuid = strtolower(trim((string) $this->provider_media_id));

        return $lesson->usesBunnyVideo() && $lessonGuid !== '' && hash_equals($lessonGuid, $stateGuid);
    }

    /** Match the source of the outer lessons row in a correlated query. */
    public function scopeMatchingLessonSource(Builder $query): void
    {
        $query->where('lessons.video_source_type', 'bunny')
            ->whereRaw("TRIM(lessons.bunny_video_id) <> ''")
            ->whereRaw('LOWER(TRIM(lesson_media_states.provider_media_id)) = LOWER(TRIM(lessons.bunny_video_id))');
    }

    public function isQuarantined(): bool
    {
        return $this->integrity_status === self::QUARANTINED || $this->quarantined_at !== null;
    }

    /** @param Builder<LessonMediaState> $query */
    public function scopeQuarantined(Builder $query): void
    {
        $query->where(fn (Builder $state) => $state
            ->whereNotNull('integrity_status')
            ->where('integrity_status', self::QUARANTINED)
            ->orWhereNotNull('quarantined_at'));
    }

    public function hasBlockingIntegrityIssue(): bool
    {
        return collect((array) $this->integrity_issues)->contains(
            fn ($issue): bool => is_array($issue)
                && in_array(
                    (string) ($issue['code'] ?? ''),
                    self::BLOCKING_INTEGRITY_CODES,
                    true
                )
        );
    }
}
