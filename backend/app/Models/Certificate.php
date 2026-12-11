<?php

namespace App\Models;

use App\Services\CertificateArtworkRenderer;
use App\Services\CertificateTextTemplateService;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * @property string|null $holder_name
 * @property string|null $course_name
 * @property string|null $certificate_design_version
 * @property string|null $certificate_completion_text
 * @property int|null $certificate_curriculum_revision
 * @property array<mixed>|null $certificate_project_evidence
 * @property array<mixed>|null $certificate_qr_snapshot
 * @property string|null $recovery_failure_code
 * @property CarbonInterface|null $recovery_failed_at
 * @property CarbonInterface|null $recovery_next_attempt_at
 */
class Certificate extends Model
{
    public const PENDING_ARTIFACT_PATH = 'pending';

    public const ARTIFACT_SUBJECT_MISSING = 'subject_missing';

    public const ARTIFACT_SNAPSHOT_INVALID = 'snapshot_invalid';

    private const TERMINAL_ARTIFACT_FAILURES = [
        self::ARTIFACT_SUBJECT_MISSING,
        self::ARTIFACT_SNAPSHOT_INVALID,
    ];

    protected $fillable = [
        'user_id',
        'public_id',
        'course_id',
        'holder_name',
        'course_name',
        'certificate_text_template_key',
        'certificate_text',
        'certificate_design_version',
        'certificate_completion_text',
        'certificate_curriculum_revision',
        'certificate_project_evidence',
        'certificate_qr_snapshot',
        'image_path',
        'generation_lease_id',
        'generated_at',
        'status',
        'verification_level',
        'revoked_at',
        'recovery_attempts',
        'recovery_next_attempt_at',
        'recovery_failed_at',
        'recovery_failure_code',
        'artifact_checked_at',
    ];

    protected $casts = [
        'generated_at' => 'datetime',
        'revoked_at' => 'datetime',
        'recovery_attempts' => 'integer',
        'recovery_next_attempt_at' => 'datetime',
        'recovery_failed_at' => 'datetime',
        'artifact_checked_at' => 'datetime',
        'certificate_curriculum_revision' => 'integer',
        'certificate_project_evidence' => 'array',
        'certificate_qr_snapshot' => 'array',
    ];

    protected static function booted(): void
    {
        static::creating(function (Certificate $certificate): void {
            if (! $certificate->public_id) {
                $certificate->public_id = (string) Str::uuid();
            }
        });

        static::updating(function (Certificate $certificate): void {
            // Even an empty suffix or an absent legacy snapshot is final.
            // Issuance fills these once on create; recovery cannot add claims.
            foreach ([
                'certificate_design_version',
                'certificate_completion_text',
                'certificate_curriculum_revision',
                'certificate_project_evidence',
                'certificate_qr_snapshot',
            ] as $attribute) {
                if ($certificate->isDirty($attribute)) {
                    $certificate->setAttribute($attribute, $certificate->getOriginal($attribute));
                }
            }
            foreach ([
                'public_id',
                'holder_name',
                'course_name',
                'certificate_text_template_key',
                'certificate_text',
                'generated_at',
                'verification_level',
            ] as $attribute) {
                $original = $certificate->getRawOriginal($attribute);
                if (
                    $certificate->isDirty($attribute)
                    && $original !== null
                    && trim((string) $original) !== ''
                ) {
                    $certificate->setAttribute($attribute, $original);
                }
            }
        });
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function scopeForUser($query, int $userId)
    {
        return $query->where('user_id', $userId);
    }

    public function scopeForCourse($query, int $courseId)
    {
        return $query->where('course_id', $courseId);
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeActiveCredential(Builder $query): Builder
    {
        return $query->where('status', 'active')->whereNull('revoked_at');
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeRevokedCredential(Builder $query): Builder
    {
        return $query->where(fn (Builder $state) => $state
            ->where('status', 'revoked')->orWhereNotNull('revoked_at'));
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeWithArtifactPath(Builder $query): Builder
    {
        return $query->whereNotIn(DB::raw('TRIM(image_path)'), ['', self::PENDING_ARTIFACT_PATH]);
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeWithIssuanceEvidence(Builder $query): Builder
    {
        // Erasure removes the file path but preserves a previously confirmed artifact.
        return $query->where(fn (Builder $evidence) => $evidence
            ->whereNotNull('artifact_checked_at')
            ->orWhere(fn (Builder $stored) => $stored->withArtifactPath()));
    }

    public function hasStoredArtifact(): bool
    {
        if (! $this->hasRecordedArtifact()) {
            return false;
        }

        try {
            return Storage::disk((string) config('certificate.disk', 'public'))->exists(trim((string) $this->image_path));
        } catch (\Throwable $exception) {
            report($exception);

            return false;
        }
    }

    public function hasRecordedArtifact(): bool
    {
        $path = trim((string) $this->image_path);

        return $path !== '' && $path !== self::PENDING_ARTIFACT_PATH && $this->isActiveCredential();
    }

    /**
     * Revocation is terminal if either persisted marker says so. Keeping this
     * rule on the model prevents a partially-written revocation from exposing
     * an artifact through one endpoint while another endpoint rejects it.
     */
    public function isRevokedCredential(): bool
    {
        return $this->status === 'revoked' || $this->revoked_at !== null;
    }

    public function isActiveCredential(): bool
    {
        return $this->status === 'active' && ! $this->isRevokedCredential();
    }

    public function verificationLabel(): string
    {
        return $this->verification_level === 'reviewed_project'
            ? 'إتمام الكورس ومراجعة المشروع'
            : 'إتمام الكورس';
    }

    public static function artifactStaleBefore(): CarbonInterface
    {
        return now()->subMinutes(max(2, (int) config('operations.certificate_recovery_stale_minutes', 5)));
    }

    public function hasTerminalArtifactFailure(): bool
    {
        return in_array($this->recovery_failure_code, self::TERMINAL_ARTIFACT_FAILURES, true);
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeRecoverableArtifact(Builder $query): Builder
    {
        return $query->activeCredential()->where(fn (Builder $recovery) => $recovery
            ->whereNull('recovery_failure_code')
            ->orWhereNotIn('recovery_failure_code', self::TERMINAL_ARTIFACT_FAILURES));
    }

    /** Called only for a pending artifact by its presenter. */
    public function canRetryPendingArtifact(): bool
    {
        if ($this->hasTerminalArtifactFailure()
            || $this->recovery_next_attempt_at?->isFuture()) {
            return false;
        }

        $stale = $this->updated_at?->lte(self::artifactStaleBefore()) === true;
        if (filled($this->generation_lease_id) && ! $stale) {
            return false;
        }

        return $this->recovery_failed_at !== null || $stale;
    }

    public function scheduledArtifactRetryAt(): ?CarbonInterface
    {
        return $this->recovery_failed_at !== null ? $this->recovery_next_attempt_at : null;
    }

    public function hasCompleteCredentialSnapshot(): bool
    {
        return Str::isUuid((string) $this->public_id)
            && (int) $this->course_id > 0
            && $this->generated_at instanceof \DateTimeInterface
            && trim((string) $this->holder_name) !== ''
            && trim((string) $this->course_name) !== ''
            && trim((string) $this->certificate_text_template_key) !== ''
            && trim((string) $this->certificate_text) !== ''
            && in_array(
                (string) $this->verification_level,
                ['completion', 'reviewed_project'],
                true
            )
            && $this->hasCompleteDesignSnapshot();
    }

    private function hasCompleteDesignSnapshot(): bool
    {
        if ($this->certificate_design_version !== CertificateArtworkRenderer::VERSION
            || $this->certificate_text !== CertificateTextTemplateService::COMPLETION_PREFIX
            || ! in_array($this->certificate_completion_text, [
                '', CertificateTextTemplateService::PROJECTS_COMPLETION,
            ], true)) {
            return false;
        }

        $revision = $this->certificate_curriculum_revision;
        $evidence = $this->certificate_project_evidence;
        if (($revision !== null && $revision < 1)
            || ! is_array($evidence) || ! array_is_list($evidence)) {
            return false;
        }
        if ($this->certificate_completion_text !== '' && $evidence === []) {
            return false;
        }
        if ($evidence !== []) {
            if ($revision === null) {
                return false;
            }
            $projectIds = [];
            $submissionIds = [];
            foreach ($evidence as $row) {
                if (! is_array($row)
                    || ! is_int($row['project_id'] ?? null) || $row['project_id'] < 1
                    || ! is_int($row['submission_id'] ?? null) || $row['submission_id'] < 1
                    || isset($projectIds[$row['project_id']])
                    || isset($submissionIds[$row['submission_id']])) {
                    return false;
                }
                $projectIds[$row['project_id']] = true;
                $submissionIds[$row['submission_id']] = true;
            }
        }

        $qr = $this->certificate_qr_snapshot;
        if (! is_array($qr) || ! in_array($qr['type'] ?? null, ['portfolio', 'certificate'], true)) {
            return false;
        }
        foreach (['url', 'title', 'hint'] as $key) {
            if (! is_string($qr[$key] ?? null) || trim($qr[$key]) === '') {
                return false;
            }
        }
        $url = parse_url($qr['url']);
        if (filter_var($qr['url'], FILTER_VALIDATE_URL) === false
            || ! is_array($url) || ($url['scheme'] ?? null) !== 'https'
            || ! isset($url['host'])
            || isset($url['user']) || isset($url['pass']) || isset($url['port'])
            || isset($url['query']) || isset($url['fragment'])) {
            return false;
        }

        if ($qr['type'] === 'portfolio' && $evidence === []) {
            return false;
        }

        return $qr['type'] === 'certificate'
            ? ($url['path'] ?? null) === '/c/'.rawurlencode((string) $this->public_id)
            : preg_match('/^\/@rokn-(?:[a-z0-9]{24}|[a-f0-9]{32})$/D', (string) ($url['path'] ?? '')) === 1;
    }
}
