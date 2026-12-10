<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Lesson;
use App\Models\SavedFolder;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Read saved items through their current publication while retaining the original membership. */
final readonly class SavedLessonQuery
{
    public function __construct(private CourseRevisionResolver $revisions) {}

    public function ownedMemberships(User $user): QueryBuilder
    {
        return DB::table('saved_folder_lessons')->whereIn(
            'saved_folder_id',
            SavedFolder::query()->ownedBy($user)->select('id')
        );
    }

    private function memberships(User $user, ?int $folderId = null): QueryBuilder
    {
        $resolved = $this->ownedMemberships($user)
            ->when($folderId !== null, fn ($query) => $query->where('saved_folder_id', $folderId))
            ->select('id', 'saved_folder_id', 'lesson_id', 'created_at')
            ->selectSub($this->revisions->currentLearnerEntitySubquery(Lesson::class, 'saved_folder_lessons.lesson_id'), 'replacement_id');

        $published = Lesson::query()->publishedLearningGraph()->select('lessons.id');

        // Fall back to the original only if it is itself still published.
        return DB::query()->fromSub($resolved, 'resolved')
            ->leftJoinSub(clone $published, 'replacement', 'replacement.id', '=', 'resolved.replacement_id')
            ->joinSub($published, 'visible', 'visible.id', '=', DB::raw('coalesce(replacement.id, resolved.lesson_id)'))
            ->groupBy('resolved.saved_folder_id', 'visible.id')
            ->select('resolved.saved_folder_id', 'visible.id as lesson_id')
            ->selectRaw('max(resolved.created_at) as saved_at, max(resolved.id) as membership_id');
    }

    /** @return Builder<Lesson> */
    private function lessons(): Builder
    {
        return Lesson::query()->with(['course.photo', 'mediaState'])->select('lessons.*');
    }

    public function savedLessons(User $user, int $perPage): LengthAwarePaginator
    {
        $memberships = $this->memberships($user);
        $latest = DB::query()->fromSub(clone $memberships, 'membership')
            ->groupBy('lesson_id')->select('lesson_id')->selectRaw('max(saved_at) as saved_at');
        $page = $this->lessons()->joinSub($latest, 'saved', 'saved.lesson_id', '=', 'lessons.id')
            ->addSelect('saved.saved_at')->orderByDesc('saved.saved_at')->orderByDesc('lessons.id')->paginate($perPage);

        if ($page->isNotEmpty()) {
            $folders = SavedFolder::query()
                ->joinSub($memberships, 'membership', 'membership.saved_folder_id', '=', 'saved_folders.id')
                ->whereIn('membership.lesson_id', $page->getCollection()->pluck('id'))
                ->orderBy('saved_folders.name')->orderBy('saved_folders.id')
                ->get(['saved_folders.id', 'saved_folders.name', 'membership.lesson_id'])->groupBy('lesson_id');
            foreach ($page as $lesson) {
                $lesson->setRelation('savedFolders', $folders->get($lesson->id, collect()));
            }
        }

        return $page;
    }

    public function folderLessons(User $user, int $folderId, int $perPage, ?int $page = null): LengthAwarePaginator
    {
        return $this->lessons()->joinSub($this->memberships($user, $folderId), 'saved', 'saved.lesson_id', '=', 'lessons.id')
            ->orderByDesc('saved.saved_at')->orderByDesc('saved.membership_id')
            ->paginate($perPage, ['*'], 'page', $page);
    }

    /** Load counts and, for folder cards, just the newest visible cover per folder. */
    public function loadSummaries(User $user, Collection $folders, bool $withCover): void
    {
        if ($folders->isEmpty()) {
            return;
        }
        $query = DB::query()->fromSub($this->memberships($user), 'saved')->whereIn('saved_folder_id', $folders->pluck('id'));
        if ($withCover) {
            $ranked = $query->select('saved_folder_id', 'lesson_id')
                ->selectRaw('count(*) over (partition by saved_folder_id) as total')
                ->selectRaw('row_number() over (partition by saved_folder_id order by saved_at desc, membership_id desc) as position');
            $first = DB::query()->fromSub($ranked, 'ranked')->where('position', 1)->get()->keyBy('saved_folder_id');
            $covers = $this->lessons()->whereKey($first->pluck('lesson_id')->unique()->values()->all())->get()->keyBy('id');
            foreach ($folders as $folder) {
                $cover = $covers->get($first->get($folder->id)?->lesson_id);
                $folder->setRelation('lessons', collect($cover ? [$cover] : []));
            }
            $counts = $first->pluck('total', 'saved_folder_id');
        } else {
            $counts = $query->groupBy('saved_folder_id')->select('saved_folder_id')
                ->selectRaw('count(*) as total')->pluck('total', 'saved_folder_id');
        }
        foreach ($folders as $folder) {
            $folder->setAttribute('lessons_count', (int) $counts->get($folder->id, 0));
        }
    }
}
