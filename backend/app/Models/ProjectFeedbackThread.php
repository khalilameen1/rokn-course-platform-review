<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

final class ProjectFeedbackThread extends Model
{
    protected $guarded = [];

    /** @return BelongsTo<ProjectSubmission, $this> */
    public function submission(): BelongsTo
    {
        return $this->belongsTo(ProjectSubmission::class);
    }

    /** @return BelongsTo<CourseEnrollment, $this> */
    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(CourseEnrollment::class);
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** @return HasMany<ProjectFeedbackMessage, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(ProjectFeedbackMessage::class, 'thread_id');
    }

    /** @return HasOne<ProjectFeedbackMessage, $this> */
    public function initialReport(): HasOne
    {
        return $this->hasOne(ProjectFeedbackMessage::class, 'thread_id')
            ->where('role', 'assistant')
            ->where('client_request_id', 'like', 'report:%')
            ->orderBy('id');
    }

    public function hasPublishedReport(): bool
    {
        if ($this->status !== 'ready') {
            return false;
        }

        $report = $this->initialReport;

        return $report?->status === ProjectFeedbackMessage::COMPLETED
            && trim((string) $report->body) !== '';
    }

    public function getRouteKeyName(): string
    {
        return 'public_id';
    }
}
