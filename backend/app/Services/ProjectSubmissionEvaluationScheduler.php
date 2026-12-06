<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\ProjectEvaluationAttempt;
use App\Jobs\EvaluateProjectSubmission;
use App\Models\ProjectSubmission;
use App\Models\User;
use App\Support\DurableJobDispatch;
use Illuminate\Support\Facades\DB;

/** Durable evaluation scheduling only: a recovery deadline never grants a pass. */
final class ProjectSubmissionEvaluationScheduler
{
    public function dispatchIfDue(ProjectSubmission $submission): ProjectSubmission
    {
        if ($submission->review_status !== ProjectSubmission::STATUS_PENDING) {
            return $submission;
        }
        $this->queueIfDue($submission);

        return $submission->fresh();
    }

    private function queueIfDue(ProjectSubmission $submission): bool
    {
        $dispatch = DB::transaction(function () use ($submission): bool {
            // Account deletion owns the learner row before scrubbing this
            // aggregate. Taking the same owner lock first prevents a delayed
            // fallback job from recreating review/progress data afterwards.
            $learner = User::query()
                ->whereKey($submission->user_id)
                ->lockForUpdate()
                ->first();
            if (! $learner || ! $learner->active) {
                return false;
            }
            $locked = ProjectSubmission::query()->lockForUpdate()->findOrFail($submission->id);
            if ($locked->review_status !== ProjectSubmission::STATUS_PENDING) {
                return false;
            }

            $metadata = (array) $locked->submission_metadata;
            $evaluation = (array) ($metadata['evaluation'] ?? []);
            if (in_array($evaluation['status'] ?? '', ['ready', 'unavailable'], true)) {
                return false;
            }
            if ($evaluation !== [] && $locked->auto_pass_at?->isFuture()) {
                return false;
            }
            if ($evaluation === []) {
                $evaluation = ProjectEvaluationAttempt::queued();
            }
            $metadata['evaluation'] = $evaluation;
            $locked->forceFill([
                'submission_metadata' => $metadata,
                'auto_pass_at' => now()->addSeconds(ProjectEvaluationAttempt::RECOVERY_DELAY_SECONDS),
            ])->save();
            return true;
        });
        if ($dispatch) {
            try {
                DurableJobDispatch::afterCommit(new EvaluateProjectSubmission((int) $submission->id));
            } catch (\Throwable $exception) {
                // The pending marker remains durable for the minute recovery worker.
                report($exception);
            }
        }

        return $dispatch;
    }

    public function recoverDue(int $limit = 100): int
    {
        $count = 0;
        ProjectSubmission::query()
            ->where('review_status', ProjectSubmission::STATUS_PENDING)
            ->whereHas('user', fn ($owners) => $owners->where('active', true))
            ->where(function ($query): void {
                $query->whereNull('auto_pass_at')->orWhere('auto_pass_at', '<=', now());
            })
            ->where(function ($query): void {
                $query->whereNull('submission_metadata->evaluation->status')
                    ->orWhereIn('submission_metadata->evaluation->status', ['queued', 'processing']);
            })
            ->orderBy('id')
            ->limit($limit)
            ->get()
            ->each(function (ProjectSubmission $submission) use (&$count): void {
                if ($this->queueIfDue($submission)) {
                    $count++;
                }
            });

        return $count;
    }
}
