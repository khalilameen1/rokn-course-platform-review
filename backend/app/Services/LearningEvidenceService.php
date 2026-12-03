<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Lesson;
use App\Models\LessonWatchEvidence;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final readonly class LearningEvidenceService
{
    public function __construct(private CourseRevisionLearnerReadService $revisionReads,
        private ProductEventService $productEvents) {}

    /** Verified progress is bounded by elapsed server time and playback rate. */
    public function recordHeartbeat(
        User $user,
        Lesson $lesson,
        int $positionSeconds,
        ?int $clientDurationSeconds,
        ?array $previousPlaybackSample = null,
        ?int $reportCourseId = null
    ): array {
        $sectionId = $lesson->courseSection?->id;
        if (! $sectionId) {
            return $this->emptyResult();
        }

        return DB::transaction(function () use (
            $user,
            $lesson,
            $sectionId,
            $positionSeconds,
            $clientDurationSeconds,
            $previousPlaybackSample,
            $reportCourseId
        ): array {
            $evidence = LessonWatchEvidence::query()
                ->where('user_id', $user->id)
                ->where('lesson_id', $lesson->id)
                ->lockForUpdate()
                ->first();
            $isNew = false;
            if (! $evidence) {
                $inserted = DB::table('lesson_watch_evidence')->insertOrIgnore([
                    'user_id' => $user->id,
                    'lesson_id' => $lesson->id,
                    'course_section_id' => $sectionId,
                    'duration_seconds' => null,
                    'verified_seconds' => 0,
                    'last_position_seconds' => max(0, $positionSeconds),
                    'last_heartbeat_at' => now(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $isNew = $inserted > 0;
                $evidence = LessonWatchEvidence::query()
                    ->where('user_id', $user->id)
                    ->where('lesson_id', $lesson->id)
                    ->lockForUpdate()
                    ->firstOrFail();
            }

            $hadCredit = (int) $evidence->verified_seconds > 0;
            $wasCompleted = $evidence->completed_at !== null;
            $trustedDuration = $this->trustedDurationSeconds($lesson);
            $observedDuration = max(
                0,
                (int) ($evidence?->duration_seconds ?? 0),
                (int) ($clientDurationSeconds ?? 0),
                (int) ($trustedDuration ?? 0)
            ) ?: null;
            $now = now();
            $credited = 0;

            if ($isNew) {
                $evidence->duration_seconds = $observedDuration;
                $evidence->last_position_seconds = max(0, $positionSeconds);
                $evidence->last_heartbeat_at = $now;
            } else {
                $previousPosition = $previousPlaybackSample !== null
                    ? (int) ($previousPlaybackSample['position_seconds'] ?? 0)
                    : (int) $evidence->last_position_seconds;
                $previousHeartbeat = $previousPlaybackSample !== null
                    ? ($previousPlaybackSample['recorded_at'] ?? null)
                    : $evidence->last_heartbeat_at;
                $sessionElapsed = $previousHeartbeat
                    ? (int) floor($previousHeartbeat->diffInSeconds($now, true))
                    : 0;
                // One learner may have the same reel open on two devices. A
                // session sequence prevents replay inside one player, while
                // this aggregate clock prevents overlapping players from both
                // crediting the same wall-clock interval and its rewards.
                $aggregateElapsed = $evidence->last_heartbeat_at
                    ? (int) floor($evidence->last_heartbeat_at->diffInSeconds($now, true))
                    : 0;
                $elapsed = $previousPlaybackSample !== null
                    ? min($sessionElapsed, $aggregateElapsed)
                    : $aggregateElapsed;
                $positionDelta = max(0, $positionSeconds - $previousPosition);
                $maxGap = max(10, (int) config('learning_evidence.maximum_heartbeat_gap_seconds', 45));
                $maxRate = max(1.0, min(2.5, (float) config('learning_evidence.maximum_playback_rate', 2.0)));
                $maxCredit = max(5, (int) config('learning_evidence.maximum_credit_per_heartbeat', (int) ceil($maxGap * $maxRate)));

                // Arrival jitter and concurrent devices can shorten the
                // credit window for legitimate playback. The event clock is
                // used only to classify jumps; credit still uses server time.
                $observedGap = min($maxGap, (int) ($previousPlaybackSample['observed_gap_seconds'] ?? 0));
                $largestContinuousDelta = (int) ceil((max($sessionElapsed, $observedGap) + 1) * $maxRate) + 1;
                if (
                    ! ($previousPlaybackSample['is_discontinuous'] ?? false)
                    && $elapsed >= 1 && $elapsed <= $maxGap
                    && $positionDelta > 0 && $positionDelta <= $largestContinuousDelta
                ) {
                    $credited = min(
                        $positionDelta,
                        (int) floor($elapsed * $maxRate),
                        $maxCredit
                    );
                }

                if ($elapsed > $maxGap && $previousPlaybackSample !== null
                    && ! ($previousPlaybackSample['is_discontinuous'] ?? false)) {
                    $credited = min($maxCredit, (int) floor($elapsed * $maxRate),
                        $this->coalescedCoverage($previousPlaybackSample, $positionSeconds, $maxGap, $maxRate));
                }

                $evidence->duration_seconds = $observedDuration;
                if ($credited > 0) {
                    // A shortened credit window covers the latest part of the sample.
                    $ranges = $this->mergeWatchedRange(
                        $evidence->watched_ranges ?? [],
                        $positionSeconds - $credited,
                        $positionSeconds
                    );
                    $covered = array_sum(array_map(static fn (array $range): int => $range[1] - $range[0], $ranges));
                    $evidence->watched_ranges = $ranges;
                    // Old totals cannot tell us which parts were watched. Keep
                    // earned completion, and count only known coverage going forward.
                    $evidence->verified_seconds = $wasCompleted
                        ? max((int) $evidence->verified_seconds, $covered)
                        : $covered;
                }
                $evidence->last_position_seconds = max(0, $positionSeconds);
                $evidence->last_heartbeat_at = $now;
            }

            $required = $this->requiredSeconds($lesson, $observedDuration);
            if ($required !== null && (int) $evidence->verified_seconds >= $required && ! $evidence->completed_at) {
                $evidence->completed_at = $now;
            }
            $evidence->save();

            // Record learning transitions in the same transaction as accepted
            // evidence. Allocation and a zero-credit heartbeat are not starts.
            // A reported end position is not itself a completion signal: the
            // existing server-qualified credit/threshold rules remain the owner.
            // Eligibility copied across a revision is not a new watch.
            if (! $wasCompleted && ! $hadCredit && $credited > 0) {
                $this->productEvents->recordLessonWatchTransition($user, $lesson,
                    $evidence, 'lesson_started', $now, $reportCourseId ?? (int) $lesson->list_id);
            }
            if (! $wasCompleted && $evidence->completed_at !== null) {
                $this->productEvents->recordLessonWatchTransition($user, $lesson,
                    $evidence, 'lesson_completed', $evidence->completed_at,
                    $reportCourseId ?? (int) $lesson->list_id);
            }

            return [
                'evidence_id' => $evidence->id,
                'verified_seconds' => (int) $evidence->verified_seconds,
                'required_seconds' => $required,
                'credited_seconds' => $credited,
                'eligible_for_completion' => $this->qualifiesForCompletion($evidence, $required),
            ];
        });
    }

    public function evidenceFor(User $user, Lesson $lesson): array
    {
        $evidence = $this->revisionReads->lessonEvidence((int) $user->id, (int) $lesson->id);
        $required = $this->requiredSeconds($lesson, $evidence?->duration_seconds);

        return [
            'evidence_id' => $evidence?->id,
            'verified_seconds' => (int) ($evidence?->verified_seconds ?? 0),
            'required_seconds' => $required,
            'credited_seconds' => 0,
            'eligible_for_completion' => $this->qualifiesForCompletion($evidence, $required),
        ];
    }

    /** @return Collection<int,int> Lessons with completion supported by playback evidence. */
    public function verifiedLessonIds(int $userId, Collection $lessonIds): Collection
    {
        if ($lessonIds->isEmpty()) {
            return collect();
        }

        $lessons = Lesson::query()->whereIn('id', $lessonIds->unique())
            ->with('mediaState:id,lesson_id,duration_seconds')->get()->keyBy('id');
        $evidence = $this->revisionReads->lessonEvidenceMap($userId, $lessons->keys());

        return $lessons->filter(fn (Lesson $lesson): bool => $this->qualifiesForCompletion(
            $evidence->get($lesson->id),
            $this->requiredSeconds($lesson)
        ))->keys();
    }

    /** Recover only the continuous tail witnessed between bounded observations. */
    private function coalescedCoverage(array $previous, int $position, int $maxGap, float $rate): int
    {
        $start = (int) ($previous['previous_observed_at_ms'] ?? 0);
        $end = (int) ($previous['observed_at_ms'] ?? 0);
        if (! $start || $end <= $start || empty($previous['checkpoints'])) {
            return 0;
        }

        $lastAt = $start;
        $lastPosition = (int) $previous['position_seconds'];
        $covered = 0;
        $hasIntermediate = false;
        $points = $previous['checkpoints'];
        $points[] = ['at' => $end, 'position' => $position];
        foreach ($points as $point) {
            $at = (int) $point['at'];
            if ($at <= $start) {
                continue; // The previous request may have succeeded despite a lost reply.
            }
            if ($at <= $lastAt || $at > $end) {
                return 0;
            }
            $hasIntermediate = $hasIntermediate || $at < $end;
            $seconds = ($at - $lastAt) / 1000;
            $delta = (int) $point['position'] - $lastPosition;
            $continuous = $seconds <= $maxGap && $delta >= 0 && $delta <= ceil($seconds * $rate) + 1;
            $covered = $continuous ? $covered + $delta : 0;
            $lastAt = $at;
            $lastPosition = (int) $point['position'];
        }

        return $hasIntermediate ? $covered : 0;
    }

    private function qualifiesForCompletion(?LessonWatchEvidence $evidence, ?int $required): bool
    {
        if (! $evidence) {
            return false;
        }

        // A completed row is an achievement captured against the duration
        // that was authoritative when the learner watched that publication.
        return $evidence->completed_at !== null
            || ($required !== null && (int) $evidence->verified_seconds >= $required);
    }

    /**
     * A learner who finishes media allocated before an atomic course publish
     * keeps that verified result on the corresponding current lesson. This is
     * not a generic evidence copier: only server-qualified completed evidence
     * reaches this boundary.
     */
    public function carryCompletedRevisionForward(
        User $user,
        Lesson $sourceLesson,
        Lesson $currentLesson,
        array $sourceEvidence
    ): ?array {
        if (! (bool) ($sourceEvidence['eligible_for_completion'] ?? false)) {
            return null;
        }
        $currentSectionId = (int) ($currentLesson->courseSection?->id ?? 0);
        $required = $this->requiredSeconds($currentLesson);
        if ($currentSectionId < 1 || $required === null) {
            return null;
        }

        return DB::transaction(function () use (
            $user,
            $currentLesson,
            $currentSectionId,
            $required,
            $sourceEvidence
        ): array {
            DB::table('lesson_watch_evidence')->insertOrIgnore([
                'user_id' => $user->id,
                'lesson_id' => $currentLesson->id,
                'course_section_id' => $currentSectionId,
                'duration_seconds' => $this->trustedDurationSeconds($currentLesson),
                'verified_seconds' => 0,
                'last_position_seconds' => 0,
                'last_heartbeat_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $target = LessonWatchEvidence::query()
                ->where('user_id', $user->id)
                ->where('lesson_id', $currentLesson->id)
                ->lockForUpdate()
                ->firstOrFail();
            $target->forceFill([
                'course_section_id' => $currentSectionId,
                'duration_seconds' => max(
                    (int) ($target->duration_seconds ?? 0),
                    (int) ($this->trustedDurationSeconds($currentLesson) ?? 0)
                ) ?: null,
                // Meeting the old published lesson's verified threshold is a
                // grandfathered completion fact, not client-supplied time.
                'verified_seconds' => max((int) $target->verified_seconds, $required),
                'last_position_seconds' => max(
                    (int) $target->last_position_seconds,
                    (int) ($sourceEvidence['required_seconds'] ?? 0)
                ),
                'last_heartbeat_at' => now(),
                'completed_at' => $target->completed_at ?? now(),
            ])->save();

            return [
                'evidence_id' => $target->id,
                'verified_seconds' => (int) $target->verified_seconds,
                'required_seconds' => $required,
                'credited_seconds' => 0,
                'eligible_for_completion' => true,
            ];
        }, 3);
    }

    public function requiredSeconds(Lesson $lesson, ?int $observedDuration = null): ?int
    {
        $minimum = max(10, (int) config('learning_evidence.minimum_verified_seconds', 20));
        $trustedDuration = $this->trustedDurationSeconds($lesson);
        // Only server-owned duration can authorize completion.
        if ($trustedDuration === null) {
            return null;
        }
        $duration = $trustedDuration;
        $fraction = max(0.5, min(0.95, (float) config('learning_evidence.required_fraction', 0.80)));

        // Short videos use the same completion fraction without the floor.
        if ($duration > 0 && $duration < $minimum) {
            return max(1, (int) ceil($duration * $fraction));
        }

        return max($minimum, (int) ceil($duration * $fraction));
    }

    private function trustedDurationSeconds(Lesson $lesson): ?int
    {
        $mediaDuration = (int) (
            $lesson->relationLoaded('mediaState')
                ? $lesson->mediaState?->duration_seconds
                : $lesson->mediaState()->value('duration_seconds')
        );
        if ($mediaDuration > 0) {
            return $mediaDuration;
        }

        return null;
    }

    /**
     * Merge overlapping or adjacent intervals on the media timeline.
     *
     * @param  list<array{int, int}>  $ranges
     * @return list<array{int, int}>
     */
    private function mergeWatchedRange(array $ranges, int $start, int $end): array
    {
        $ranges[] = [$start, $end];
        usort($ranges, static fn (array $left, array $right): int => $left[0] <=> $right[0]);
        $merged = [];
        foreach ($ranges as [$start, $end]) {
            $last = array_key_last($merged);
            if ($last !== null && $start <= $merged[$last][1]) {
                $merged[$last][1] = max($end, $merged[$last][1]);
            } else {
                $merged[] = [$start, $end];
            }
        }

        return $merged;
    }

    private function emptyResult(): array
    {
        return [
            'evidence_id' => null,
            'verified_seconds' => 0,
            'required_seconds' => 0,
            'credited_seconds' => 0,
            'eligible_for_completion' => false,
        ];
    }
}
