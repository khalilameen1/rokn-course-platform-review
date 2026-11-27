<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\CourseCompleted;
use App\Models\Course;
use App\Models\CourseEnrollment;
use App\Models\User;
use App\Services\FinancialEntitlementHoldReadService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;

class AwardLevelBadge implements ShouldQueue
{
    use InteractsWithQueue;

    public bool $afterCommit = true;

    public int $tries = 3;

    public int $timeout = 30;

    public bool $failOnTimeout = true;

    public array $backoff = [10, 60, 180];

    /**
     * Handle the event.
     */
    public function handle(CourseCompleted $event): void
    {
        DB::transaction(function () use ($event): void {
            $user = User::query()->whereKey($event->resolvedUserId())->lockForUpdate()->first();
            if (! $user) {
                return;
            }

            $course = Course::query()->whereKey($event->resolvedCourseId())->sharedLock()->first();
            if ($course && $this->awardsBadge($course)) {
                $this->grant($course, (int) $user->id);
            }
        }, 3);
    }

    public function backfill(Course $course, FinancialEntitlementHoldReadService $holds, bool $dryRun): int
    {
        if (! $course->isPublishedForLearning() || ! $this->awardsBadge($course)) {
            throw new \DomainException('The course must be published and configured to award a badge.');
        }

        $count = 0;
        foreach ($this->missingCompletedEnrollments($course)->lazyById() as $enrollment) {
            $eligible = $dryRun
                ? ! $holds->enrollmentHasActiveHold($enrollment)
                : $this->grantHistoricalCompletion($course, $enrollment, $holds);
            $count += (int) $eligible;
        }

        return $count;
    }

    private function grantHistoricalCompletion(
        Course $expected,
        CourseEnrollment $candidate,
        FinancialEntitlementHoldReadService $holds
    ): bool {
        return DB::transaction(function () use ($expected, $candidate, $holds): bool {
            $user = User::query()->whereKey($candidate->user_id)->lockForUpdate()->first();
            if (! $user) {
                return false;
            }

            $course = Course::query()->whereKey($expected->id)->sharedLock()->first();
            if (
                ! $course || $course->is_coming_soon || ! $this->awardsBadge($course)
                || (int) $course->level_id !== (int) $expected->level_id
            ) {
                throw new \DomainException('The course badge changed during backfill. Review the new configuration before rerunning.');
            }

            // Re-read eligibility after the learner and course locks. Refunds
            // and financial holds can change while the batch is in progress.
            $enrollment = $this->missingCompletedEnrollments($course)
                ->whereKey($candidate->id)
                ->where('user_id', $user->id)
                ->first();

            return $enrollment !== null
                && ! $holds->enrollmentHasActiveHold($enrollment)
                && $this->grant($course, (int) $user->id);
        }, 3);
    }

    /** @return Builder<CourseEnrollment> */
    private function missingCompletedEnrollments(Course $course): Builder
    {
        return CourseEnrollment::query()
            ->where('course_id', $course->id)
            ->active()
            ->where('completed_curriculum_revision', '>', 0)
            ->whereNotNull('curriculum_completed_at')
            ->whereIn('user_id', User::query()->active()->students()->select('id'))
            ->whereNotExists(function (QueryBuilder $awards) use ($course): void {
                $awards->selectRaw('1')->from('user_level')
                    ->where('level_id', $course->level_id)
                    ->whereColumn('user_id', 'course_enrollments.user_id')
                    ->whereColumn('course_id', 'course_enrollments.course_id');
            });
    }

    private function awardsBadge(Course $course): bool
    {
        return (bool) $course->level_id && $course->awards_badge
            && in_array($course->badge_track, ['professional', 'freelance'], true);
    }

    /** The caller holds the learner lock and a shared lock on the course. */
    private function grant(Course $course, int $userId): bool
    {
        $identity = ['user_id' => $userId, 'level_id' => $course->level_id, 'course_id' => $course->id];
        if (DB::table('user_level')->where($identity)->exists()) {
            return false;
        }

        $now = now();

        return DB::table('user_level')->insert($identity + [
            'earned_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
}
