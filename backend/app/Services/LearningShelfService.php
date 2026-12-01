<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\CourseAuthoringRevision;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Rank the shelf before paging so an older enrollment watched today stays first. */
final readonly class LearningShelfService
{
    public function __construct(private LearningDashboardService $learning) {}

    public function firstPage(User $user, int $size): array
    {
        $enrolled = $this->learning->enrollments($user)->orderByDesc('access_granted_at')
            ->orderByDesc('course_id')->pluck('course_id')->map(fn ($id): int => (int) $id);
        if ($enrolled->count() <= $size) {
            $items = $enrolled->isEmpty() ? collect() : $this->learning->forUser($user, $size, courseIds: $enrolled->all())['items'];

            return $this->page($items, [], $items, $enrolled->count());
        }

        // Untouched courses have no activity to rank or progress to summarize.
        // Resolve the remaining candidates with the very same revision and watch
        // rules used by the player. Keep compact ranking facts across batches.
        $rank = collect();
        foreach ($enrolled->intersect($this->activityCandidates($user))->chunk(50) as $batch) {
            foreach ($this->learning->forUser($user, 50, courseIds: $batch->values()->all(), activityOnly: true)['items'] as $row) {
                $rank->put($row['course_id'], [
                    'last_activity_at' => $row['last_activity_at'], 'learning_started' => $row['learning_started'],
                    'progress_percentage' => $row['progress_percentage'],
                ]);
            }
        }
        $ordered = $enrolled->sortByDesc(fn (int $id) => $rank->get($id)['last_activity_at'] ?? '')->values();
        $first = $ordered->take($size)->all();
        $items = $this->learning->forUser($user, $size, courseIds: $first)['items']->keyBy('course_id');

        return $this->page(collect($first)->map(fn ($id) => $items->get($id))->filter()->values(),
            $ordered->slice($size)->values()->all(), $rank, $enrolled->count());
    }

    private function page(Collection $items, array $remaining, Collection $facts, int $count): array
    {
        return [
            'items' => $items,
            'pagination' => ['has_more' => false, 'next_cursor' => null],
            'shelf' => ['remaining_course_ids' => $remaining,
                'has_active' => $facts->contains(fn ($row) => $row['learning_started'] && $row['progress_percentage'] < 100),
                'all_completed' => $count > 0 && $count === $facts->count() && $facts->every(fn ($row) => $row['progress_percentage'] >= 100)],
        ];
    }

    /** Includes archived course owners when publication moved the original sections. */
    private function activityCandidates(User $user): Collection
    {
        $progress = DB::table('student_section_progress as p')->join('course_sections as s', 's.id', '=', 'p.course_section_id')
            ->where('p.user_id', $user->id)->select('s.course_id');
        $projects = DB::table('project_submissions as p')->join('course_sections as s', 's.sectionable_id', '=', 'p.project_id')
            ->where('s.sectionable_type', Project::class)->where('p.user_id', $user->id)->select('s.course_id');
        $activity = $progress->union($projects);
        if ($user->watch_history_enabled) {
            $activity->union(DB::table('watching_logs')->where('user_id', $user->id)->select('course_id'));
        }
        $ids = DB::query()->fromSub($activity, 'learner_activity')->pluck('course_id');

        return $ids->merge(CourseAuthoringRevision::query()->where('status', CourseAuthoringRevision::ARCHIVED)
            ->whereIntegerInRaw('revision_course_id', $ids)->pluck('canonical_course_id'))->unique();
    }
}
