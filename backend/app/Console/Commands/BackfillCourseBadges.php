<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Listeners\AwardLevelBadge;
use App\Models\Course;
use App\Services\FinancialEntitlementHoldReadService;
use Illuminate\Console\Command;

final class BackfillCourseBadges extends Command
{
    protected $signature = 'badges:backfill {course : Published course ID} {--dry-run : Count eligible learners without granting badges}';

    protected $description = 'Grant the current course badge to learners who already completed the course';

    public function handle(AwardLevelBadge $badges, FinancialEntitlementHoldReadService $holds): int
    {
        $courseId = filter_var($this->argument('course'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $course = $courseId === false ? null : Course::query()->find($courseId);
        if (! $course) {
            $this->error('Course not found.');

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        try {
            $count = $badges->backfill($course, $holds, $dryRun);
        } catch (\DomainException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info($dryRun ? "Eligible learners: {$count}" : "Badges granted: {$count}");

        return self::SUCCESS;
    }
}
