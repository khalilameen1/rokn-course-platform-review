<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\RecordsStaffChanges;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * @property bool|0|1 $trainer_requested
 */
class ProjectSubmission extends Model
{
    use RecordsStaffChanges;

    public const CLIENT_SUBMISSION_ID_MAX_LENGTH = 100;

    public const STATUS_PENDING = 'pending';

    public const STATUS_PASSED = 'passed';

    public const STATUS_NEEDS_RESUBMISSION = 'needs_resubmission';

    public const EFFORT_VALID = 'valid';

    public const EFFORT_INVALID = 'invalid';

    public const EFFORT_UNKNOWN = 'unknown';

    protected $fillable = [
        'trainer_requested',
        'public_id',
        'user_id',
        'project_id',
        'idempotency_key',
        'submission_text',
        'submission_file',
        'original_file_name',
        'mime_type',
        'file_size',
        'submission_metadata',
        'evaluation_snapshot',
        'effort_status',
        'review_status',
        'review_source',
        'score',
        'feedback',
        'submitted_at',
        'auto_pass_at',
        'reviewed_at',
        'reviewed_by',
    ];

    protected $casts = [
        'submission_metadata' => 'array',
        'evaluation_snapshot' => 'array',
        'submitted_at' => 'datetime',
        'auto_pass_at' => 'datetime',
        'reviewed_at' => 'datetime',
        'file_size' => 'integer',
        'score' => 'integer',
    ];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** @return BelongsTo<User, $this> */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by')->withTrashed();
    }

    /** @return HasOne<ProjectFeedbackThread, $this> */
    public function feedbackThread(): HasOne
    {
        return $this->hasOne(ProjectFeedbackThread::class, 'submission_id');
    }

    public function canReceiveStaffDecision(): bool
    {
        return $this->review_status === self::STATUS_PENDING;
    }

    public function awaitsHumanReview(): bool
    {
        return $this->review_status === self::STATUS_PENDING
            && filled(data_get($this->submission_metadata, 'human_review_requested_at'));
    }

    public function hasHumanReviewWindow(): bool
    {
        $deadline = data_get($this->submission_metadata, 'human_review_until');

        return $this->review_status === self::STATUS_NEEDS_RESUBMISSION
            && $this->review_source === 'relevance_review'
            && ! data_get($this->submission_metadata, 'files_purged_at')
            && is_string($deadline)
            && $deadline > now()->utc()->toIso8601String();
    }

    public function canRequestHumanReview(): bool
    {
        return ! $this->awaitsHumanReview() && (
            ($this->review_status === self::STATUS_PENDING
                && data_get($this->submission_metadata, 'evaluation.status') === 'unavailable')
            || $this->hasHumanReviewWindow()
        );
    }

    /**
     * The submission row is the only project-result authority.
     *
     * @return array{
     *   status:string,
     *   passed:bool,
     *   score:?int,
     *   feedback:?string,
     *   source:?string,
     *   assessment_type:?string,
     *   skill_verified:bool,
     *   progression_credit:bool,
     *   reviewed_at:mixed
     * }
     */
    public function reviewOutcome(): array
    {
        $submissionMetadata = is_array($this->submission_metadata)
            ? $this->submission_metadata
            : [];
        $status = (string) $this->review_status;

        return [
            'status' => $status,
            'passed' => $status === self::STATUS_PASSED,
            'score' => $this->score,
            'feedback' => $this->feedback,
            'source' => $this->review_source,
            'assessment_type' => $submissionMetadata['assessment_type'] ?? null,
            'skill_verified' => (bool) ($submissionMetadata['skill_verified'] ?? false),
            'progression_credit' => (bool) (
                $submissionMetadata['progression_credit']
                ?? ($status === self::STATUS_PASSED)
            ),
            'reviewed_at' => $this->reviewed_at,
        ];
    }

    /** @return HasMany<AiInputAttachment, $this> */
    public function aiInputAttachments(): HasMany
    {
        return $this->hasMany(AiInputAttachment::class, 'owner_id')
            ->where('owner_type', AiInputAttachment::OWNER_PROJECT_SUBMISSION);
    }

    /**
     * The disk is immutable upload metadata, not a process-wide assumption.
     * Rows created before this contract used the private local disk.
     */
    public function getSubmissionDiskAttribute(): string
    {
        $disk = (string) data_get($this->submission_metadata, 'storage_disk', 'local');

        return $disk !== '' && is_array(config("filesystems.disks.{$disk}"))
            ? $disk
            : 'local';
    }

    /** @return list<string> */
    public function submissionDiskCandidates(): array
    {
        return array_values(array_unique([
            $this->submission_disk,
            // Compatibility for files written before private storage shipped.
            'local',
            'public',
        ]));
    }

    /** @return list<array{disk:string,path:string}> */
    public function storedFilePaths(bool $includeFallbackDisks = false): array
    {
        $paths = [];
        $defaultDisk = $this->submission_disk;
        if (trim((string) $this->submission_file) !== '') {
            $disks = $includeFallbackDisks ? $this->submissionDiskCandidates() : [$defaultDisk];
            foreach ($disks as $disk) {
                $paths[] = ['disk' => $disk, 'path' => (string) $this->submission_file];
            }
        }
        foreach ((array) data_get($this->submission_metadata, 'files', []) as $file) {
            if (is_array($file) && trim((string) ($file['path'] ?? '')) !== '') {
                $paths[] = [
                    'disk' => trim((string) ($file['storage_disk'] ?? '')) ?: $defaultDisk,
                    'path' => (string) $file['path'],
                ];
            }
        }

        return $paths;
    }

    public function getRouteKeyName(): string
    {
        return 'public_id';
    }
}
