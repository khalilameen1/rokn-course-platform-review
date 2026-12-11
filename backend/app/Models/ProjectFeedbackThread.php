<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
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
            ->ofMany(['id' => 'min'], fn (Builder $messages) => $messages
                ->where('role', 'assistant')
                ->where('client_request_id', 'like', 'report:%'));
    }

    /** @return HasOne<ProjectFeedbackMessage, $this> */
    public function publishedInitialReport(): HasOne
    {
        // Check the first report, even if later messages are already complete.
        return $this->initialReport()
            ->where('status', ProjectFeedbackMessage::COMPLETED)
            ->whereRaw("TRIM(REPLACE(REPLACE(REPLACE(REPLACE(body, CHAR(9), ''), CHAR(10), ''), CHAR(11), ''), CHAR(13), '')) <> ''");
    }

    /** @param Builder<self> $query */
    public function scopePublishedReport(Builder $query): void
    {
        $query->where('status', 'ready')->whereHas('publishedInitialReport');
    }

    public function hasPublishedReport(): bool
    {
        if ($this->status !== 'ready') {
            return false;
        }

        return (bool) ($this->getAttribute('published_initial_report_exists')
            ?? $this->publishedInitialReport()->exists());
    }

    public function getRouteKeyName(): string
    {
        return 'public_id';
    }
}
