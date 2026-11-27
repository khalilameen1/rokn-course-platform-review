<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Lesson;
use App\Models\SavedFolder;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class SavedLibraryService
{
    public const MAX_FOLDERS_PER_USER = 100;

    public const FOLDER_PREVIEW_LIMIT = 100;

    public function __construct(
        private readonly CourseEntitlementService $courseAccess,
        private readonly CourseRevisionResolver $revisions,
        private readonly SavedLessonQuery $reads,
    ) {}

    public function savedLessons(User $user, int $perPage): LengthAwarePaginator
    {
        return $this->reads->savedLessons($user, $perPage);
    }

    public function folders(User $user): Collection
    {
        $folders = SavedFolder::query()->where('user_id', $user->id)
            ->orderByDesc('created_at')->orderByDesc('id')
            ->limit(self::MAX_FOLDERS_PER_USER)->get();
        $this->reads->loadSummaries($user, $folders, withCover: true);

        return $folders;
    }

    /** @return array{folder:?SavedFolder,created:bool,request_conflict:bool,limit_reached:bool} */
    public function createFolder(User $user, string $inputName, string $requestId): array
    {
        $name = SavedFolder::cleanName($inputName);
        $normalizedName = SavedFolder::normalizeName($name);

        [$folder, $created, $requestConflict, $limitReached] = DB::transaction(
            function () use ($user, $name, $normalizedName, $requestId): array {
                User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

                $byRequest = SavedFolder::query()
                    ->where('user_id', $user->id)
                    ->where('client_request_id', $requestId)
                    ->first();
                if ($byRequest) {
                    return [
                        $byRequest,
                        false,
                        (string) $byRequest->normalized_name !== $normalizedName,
                        false,
                    ];
                }

                $existing = SavedFolder::query()
                    ->where('user_id', $user->id)
                    ->where('normalized_name', $normalizedName)
                    ->first();
                if ($existing) {
                    return [$existing, false, false, false];
                }

                if (SavedFolder::query()->where('user_id', $user->id)->count() >= self::MAX_FOLDERS_PER_USER) {
                    return [null, false, false, true];
                }

                return [SavedFolder::create([
                    'user_id' => $user->id,
                    'name' => $name,
                    'normalized_name' => $normalizedName,
                    'client_request_id' => $requestId,
                ]), true, false, false];
            }
        );

        if ($folder && ! $created && ! $requestConflict) {
            $this->reads->loadSummaries($user, collect([$folder]), withCover: true);
        }

        return [
            'folder' => $folder,
            'created' => $created,
            'request_conflict' => $requestConflict,
            'limit_reached' => $limitReached,
        ];
    }

    /** @return array{folder:SavedFolder,lessons:Collection}|null */
    public function folder(User $user, int $folderId): ?array
    {
        $result = $this->folderLessons($user, $folderId, self::FOLDER_PREVIEW_LIMIT, 1);
        if ($result === null) {
            return null;
        }

        $result['folder']->setAttribute('lessons_count', $result['lessons']->total());

        return ['folder' => $result['folder'], 'lessons' => collect($result['lessons']->items())];
    }

    /** @return array{folder:SavedFolder,lessons:LengthAwarePaginator}|null */
    public function folderLessons(User $user, int $folderId, int $perPage, ?int $page = null): ?array
    {
        $folder = SavedFolder::query()->where('user_id', $user->id)->find($folderId);
        if (! $folder) {
            return null;
        }

        return ['folder' => $folder, 'lessons' => $this->reads->folderLessons($user, $folderId, $perPage, $page)];
    }

    /** @return array{lesson_id:int,is_saved:bool,folders:Collection}|null */
    public function lessonFolders(User $user, int $lessonId): ?array
    {
        $currentLessonId = $this->currentLessonId($lessonId);
        $lesson = Lesson::query()->publishedLearningGraph()->find($currentLessonId);
        if (! $lesson) {
            return null;
        }

        $aliases = $this->revisions->equivalentEntityIds(Lesson::class, (int) $lesson->id);
        $savedFolderIds = DB::table('saved_folder_lessons')
            ->join('saved_folders', 'saved_folders.id', '=', 'saved_folder_lessons.saved_folder_id')
            ->where('saved_folders.user_id', $user->id)
            ->whereIn('saved_folder_lessons.lesson_id', $aliases)
            ->pluck('saved_folders.id')
            ->map(fn ($folderId) => (int) $folderId)
            ->flip();

        $folders = SavedFolder::query()
            ->where('user_id', $user->id)
            ->latest('updated_at')
            ->latest('id')
            ->limit(self::MAX_FOLDERS_PER_USER)
            ->get();
        $this->reads->loadSummaries($user, $folders, withCover: false);
        $folders = $folders->map(fn (SavedFolder $folder): array => [
            'id' => (int) $folder->id,
            'name' => (string) $folder->name,
            'lessons_count' => (int) $folder->lessons_count,
            'contains_lesson' => isset($savedFolderIds[$folder->id]),
            'updated_at' => $folder->updated_at,
        ]);

        return [
            'lesson_id' => (int) $lesson->id,
            'is_saved' => $savedFolderIds->isNotEmpty(),
            'folders' => $folders,
        ];
    }

    /** @param list<int> $lessonIds */
    public function savedLessonIds(User $user, array $lessonIds): Collection
    {
        $inputIds = collect($lessonIds)->map(static fn ($id) => (int) $id)->unique()->values();
        $currentByInput = $this->revisions->currentLearnerEntityMap(Lesson::class, $inputIds);
        $aliases = $this->revisions->equivalentEntityMap(
            Lesson::class,
            collect($currentByInput)->values()->unique()
        );
        // Collection::flatMap reindexes numeric keys. Lesson identifiers are
        // numeric, so using it here could report the saved state of a different
        // reel. Build the lookup explicitly and keep the database IDs intact.
        $aliasToCurrent = collect();
        foreach ($aliases as $currentId => $ids) {
            foreach ($ids as $id) {
                $aliasToCurrent->put((int) $id, (int) $currentId);
            }
        }
        $savedCurrentIds = DB::table('saved_folder_lessons')
            ->join('saved_folders', 'saved_folders.id', '=', 'saved_folder_lessons.saved_folder_id')
            ->where('saved_folders.user_id', $user->id)
            ->whereIn('saved_folder_lessons.lesson_id', $aliasToCurrent->keys())
            ->distinct()
            ->orderBy('saved_folder_lessons.lesson_id')
            ->pluck('saved_folder_lessons.lesson_id')
            ->map(fn ($id) => (int) $aliasToCurrent->get((int) $id))
            ->unique()
            ->flip();

        return $inputIds
            ->filter(fn (int $inputId): bool => $savedCurrentIds->has(
                (int) ($currentByInput[$inputId] ?? $inputId)
            ))
            ->values();
    }

    /** @return array{status:string,lesson?:Lesson,folder?:SavedFolder,inserted?:bool} */
    public function save(User $user, int $folderId, int $lessonId): array
    {
        $currentLessonId = $this->currentLessonId($lessonId);
        $lesson = Lesson::with(['course', 'courseSection'])->find($currentLessonId);
        if (! $lesson) {
            return ['status' => 'lesson_unavailable'];
        }

        $courseId = (int) $lesson->list_id;
        $course = $lesson->course;
        $section = $lesson->courseSection;
        if (
            ! $course
            || ! $section
            || ! $course->isPublishedForLearning()
            || (int) $section->course_id !== $courseId
            || $section->getSectionType() !== 'lesson'
            || (int) $section->sectionable_id !== (int) $lesson->id
        ) {
            return ['status' => 'lesson_unavailable'];
        }

        $hasAccess = $courseId > 0
            && $this->courseAccess->hasLearningAccess((int) $user->id, $courseId);
        if (! $hasAccess && ! (bool) $lesson->is_opened) {
            return ['status' => 'forbidden'];
        }

        $saved = DB::transaction(function () use ($folderId, $user, $lesson): ?array {
            $folder = SavedFolder::query()
                ->whereKey($folderId)
                ->where('user_id', $user->id)
                ->lockForUpdate()
                ->first();
            if (! $folder) {
                return null;
            }

            $aliases = $this->revisions->equivalentEntityIds(Lesson::class, (int) $lesson->id);
            $alreadySaved = DB::table('saved_folder_lessons')
                ->where('saved_folder_id', $folder->id)
                ->whereIn('lesson_id', $aliases)
                ->exists();
            $inserted = DB::table('saved_folder_lessons')->insertOrIgnore([
                'saved_folder_id' => (int) $folder->id,
                'lesson_id' => (int) $lesson->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            if (! DB::table('saved_folder_lessons')
                ->where('saved_folder_id', $folder->id)
                ->where('lesson_id', $lesson->id)
                ->exists()) {
                throw new \RuntimeException('Saved lesson membership was not persisted.');
            }

            DB::table('saved_folder_lessons')
                ->where('saved_folder_id', $folder->id)
                ->whereIn('lesson_id', array_diff($aliases, [(int) $lesson->id]))
                ->delete();

            return [
                'folder' => $folder,
                'inserted' => ! $alreadySaved && (bool) $inserted,
            ];
        }, 3);
        if ($saved === null) {
            return ['status' => 'folder_unavailable'];
        }

        return [
            'status' => 'saved',
            'lesson' => $lesson,
            'folder' => $saved['folder'],
            'inserted' => $saved['inserted'],
        ];
    }

    public function deleteFolder(User $user, int $folderId): bool
    {
        return (bool) SavedFolder::query()
            ->whereKey($folderId)
            ->where('user_id', $user->id)
            ->delete();
    }

    /**
     * Remove the lesson from one list. still_saved tells the client whether
     * another of the learner's lists keeps it, so the bookmark stays filled
     * (Facebook Saved: removing from a collection is not unsaving).
     *
     * @return array{removed:int,still_saved:bool}|null null when the list is not the learner's
     */
    public function remove(User $user, int $folderId, int $lessonId): ?array
    {
        $aliases = $this->aliases($lessonId);

        return DB::transaction(function () use ($user, $folderId, $aliases): ?array {
            $folder = SavedFolder::query()
                ->whereKey($folderId)
                ->where('user_id', $user->id)
                ->lockForUpdate()
                ->first();
            if (! $folder) {
                return null;
            }

            $removed = DB::table('saved_folder_lessons')
                ->where('saved_folder_id', $folder->id)
                ->whereIn('lesson_id', $aliases)
                ->delete();
            $stillSaved = DB::table('saved_folder_lessons')
                ->join('saved_folders', 'saved_folders.id', '=', 'saved_folder_lessons.saved_folder_id')
                ->where('saved_folders.user_id', $user->id)
                ->whereIn('saved_folder_lessons.lesson_id', $aliases)
                ->exists();

            return ['removed' => $removed, 'still_saved' => $stillSaved];
        }, 3);
    }

    public function removeEverywhere(User $user, int $lessonId): int
    {
        $aliases = $this->aliases($lessonId);

        return DB::transaction(function () use ($user, $aliases): int {
            $folders = SavedFolder::query()
                ->where('user_id', $user->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->pluck('id');
            if ($folders->isEmpty()) {
                return 0;
            }

            return DB::table('saved_folder_lessons')
                ->whereIn('saved_folder_id', $folders)
                ->whereIn('lesson_id', $aliases)
                ->delete();
        }, 3);
    }

    private function currentLessonId(int $lessonId): int
    {
        return (int) (
            $this->revisions->currentLearnerEntityMap(Lesson::class, [$lessonId])[$lessonId]
            ?? $lessonId
        );
    }

    /** @return list<int> */
    private function aliases(int $lessonId): array
    {
        return $this->revisions->equivalentEntityIds(
            Lesson::class,
            $this->currentLessonId($lessonId)
        );
    }
}
