<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\CourseCompleted;
use App\Models\Course;
use App\Models\User;
use App\Services\LearningRewardService;

final class AwardCourseCompletionReward
{
    public function __construct(
        private readonly LearningRewardService $rewards
    ) {}

    public function handle(CourseCompleted $event): void
    {
        $user = User::query()->find($event->resolvedUserId());
        $course = Course::withTrashed()->find($event->resolvedCourseId());
        if (! $user || ! $course) {
            return;
        }

        $this->rewards->awardCourseCompletion(
            $user,
            $course,
            $event->rewardContract
        );
    }
}
