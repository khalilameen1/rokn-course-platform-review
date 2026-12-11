<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Course;
use App\Models\CourseAuthoringRevision;
use App\Models\CourseSection;
use App\Models\Lesson;
use App\Models\PlaybackSession;
use App\Models\Project;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Resolves draft/published identities and learner continuity without authoring writes. */
final class CourseRevisionResolver
{
    public function canonicalFor(Course $course): Course
    {
        $canonicalId = $this->originIdFor((int) $course->id);

        return $canonicalId !== null ? Course::query()->findOrFail($canonicalId) : $course;
    }

    /** Reporting retains deleted course identities without opening authoring access. */
    public function reportingIdFor(int $courseId): int
    {
        return (int) Course::withTrashed()->findOrFail($this->originIdFor($courseId) ?? $courseId, ['id'])->id;
    }

    public function reportingArchiveIdsFor(int $canonicalCourseId): Builder
    {
        return CourseAuthoringRevision::query()
            ->where('canonical_course_id', $canonicalCourseId)
            ->where('status', CourseAuthoringRevision::ARCHIVED)
            ->select('revision_course_id')
            ->toBase();
    }

    /** Earned rewards retain their course identity after archival or soft deletion. */
    public function archivedOriginFor(Course $course): Course
    {
        $canonicalId = $this->originIdFor((int) $course->id, CourseAuthoringRevision::ARCHIVED);

        return $canonicalId !== null ? (Course::withTrashed()->find($canonicalId) ?? $course) : $course;
    }

    private function originIdFor(int $courseId, ?string $status = null): ?int
    {
        $id = CourseAuthoringRevision::query()->where('revision_course_id', $courseId)
            ->when($status !== null, fn ($query) => $query->where('status', $status))
            ->value('canonical_course_id');

        return $id === null ? null : (int) $id;
    }

    /** Return an existing working revision without creating one on a read. */
    public function activeDraftFor(Course $course): ?Course
    {
        $canonical = $this->canonicalFor($course);
        $revision = CourseAuthoringRevision::query()
            ->where('canonical_course_id', $canonical->id)
            ->where('active_slot', CourseAuthoringRevision::draftSlot((int) $canonical->id))
            ->first(['canonical_course_id', 'revision_course_id', 'status', 'active_slot']);

        return $revision?->isActiveDraft()
            ? Course::query()->find($revision->revision_course_id)
            : null;
    }

    public function authoringCourseFor(Course $course): Course
    {
        return $this->activeDraftFor($course) ?? $this->canonicalFor($course);
    }

    public function explicitCatalogVisibility(Course $draft): ?bool
    {
        $value = DB::table('course_authoring_revision_entities as choices')
            ->join('course_authoring_revisions as revisions', 'revisions.id', '=', 'choices.course_authoring_revision_id')
            ->where('revisions.revision_course_id', $draft->id)
            ->where('revisions.status', CourseAuthoringRevision::DRAFT)
            ->where('choices.entity_type', CourseAuthoringRevision::CATALOG_VISIBILITY)
            ->value('choices.source_entity_id');

        return $value === null ? null : (bool) $value;
    }

    public function isManagedDraft(Course $course): bool
    {
        $revision = CourseAuthoringRevision::query()
            ->where('revision_course_id', $course->id)
            ->first(['status', 'active_slot', 'canonical_course_id']);

        return $revision?->isActiveDraft() ?? false;
    }

    public function explicitHeroSelection(Course $draft): ?bool
    {
        $revisionId = CourseAuthoringRevision::query()
            ->where('revision_course_id', $draft->id)
            ->where('status', CourseAuthoringRevision::DRAFT)
            ->value('id');
        if (! $revisionId) {
            return null;
        }

        $explicit = DB::table('course_authoring_revision_entities')
            ->where('course_authoring_revision_id', $revisionId)
            ->where('entity_type', CourseAuthoringRevision::HERO_SELECTION_MARKER)
            ->exists();

        return $explicit ? (bool) $draft->is_main_course : null;
    }

    public function activeArchiveForCourse(Course $course): ?CourseAuthoringRevision
    {
        return CourseAuthoringRevision::query()
            ->where('revision_course_id', $course->id)
            ->where('status', CourseAuthoringRevision::ARCHIVED)
            ->where('retain_until', '>', now())
            ->latest('id')->first();
    }

    /**
     * Resolve the one narrow grace case: a player allocated before publish is
     * allowed to finish its old media. The mapping points progress back at the
     * stable canonical course; it never grants discovery or a new old session.
     *
     * @return array{revision:CourseAuthoringRevision,session:PlaybackSession,canonical_course:Course,current_lesson:?Lesson,current_section:?CourseSection}|null
     */
    public function archivedPlaybackContinuation(
        User $user,
        Lesson $lesson,
        ?string $playbackSessionId
    ): ?array {
        $playbackSessionId = trim((string) $playbackSessionId);
        if ($playbackSessionId === '') {
            return null;
        }

        $archiveCourse = $lesson->relationLoaded('course')
            ? $lesson->course
            : $lesson->course()->first();
        if (! $archiveCourse) {
            return null;
        }

        $revision = $this->activeArchiveForCourse($archiveCourse);
        if (! $revision || ! $revision->published_at) {
            return null;
        }

        $session = PlaybackSession::query()
            ->whereKey($playbackSessionId)
            ->where('user_id', $user->id)
            ->where('lesson_id', $lesson->id)
            ->whereNull('ended_at')
            ->withinLifetime()
            ->where('started_at', '<=', $revision->published_at)
            ->first();
        if (! $session) {
            return null;
        }

        $mappings = DB::table('course_authoring_revision_entities')
            ->where('course_authoring_revision_id', $revision->id)
            ->whereIn('entity_type', [Lesson::class, CourseSection::class])
            ->whereIn('source_entity_id', array_filter([
                (int) $lesson->id,
                (int) ($lesson->courseSection?->id ?? 0),
            ]))
            ->get()
            ->keyBy(fn ($row): string => $row->entity_type.':'.$row->source_entity_id);

        $currentLessonId = $mappings->get(Lesson::class.':'.$lesson->id)?->revision_entity_id;
        $oldSectionId = (int) ($lesson->courseSection?->id ?? 0);
        $currentSectionId = $mappings->get(CourseSection::class.':'.$oldSectionId)?->revision_entity_id;
        $currentLesson = $currentLessonId
            ? Lesson::query()->with(['courseSection', 'mediaState'])->find($currentLessonId)
            : null;
        $currentSection = $currentSectionId
            ? CourseSection::query()->find($currentSectionId)
            : null;
        if (
            $currentLesson
            && $currentSection
            && (
                (int) $currentLesson->list_id !== (int) $revision->canonical_course_id
                || (int) $currentSection->course_id !== (int) $revision->canonical_course_id
                || $currentSection->getSectionType() !== 'lesson'
                || (int) $currentSection->sectionable_id !== (int) $currentLesson->id
            )
        ) {
            $currentLesson = null;
            $currentSection = null;
        }

        return [
            'revision' => $revision,
            'session' => $session,
            'canonical_course' => Course::query()->findOrFail($revision->canonical_course_id),
            'current_lesson' => $currentLesson,
            'current_section' => $currentSection,
        ];
    }

    /**
     * Return every historical ID equivalent to a current entity, following
     * successive publish mappings backwards. The current ID is always first.
     *
     * @return list<int>
     */
    public function equivalentEntityIds(string $entityType, int $currentId): array
    {
        return $this->equivalentEntityMap($entityType, [$currentId])[$currentId] ?? [$currentId];
    }

    /**
     * @param  iterable<int>  $currentIds
     * @return array<int,list<int>>
     */
    public function equivalentEntityMap(string $entityType, iterable $currentIds): array
    {
        $currentIds = collect($currentIds)->map(fn ($id): int => (int) $id)
            ->filter()->unique()->values()->all();
        $aliases = array_fill_keys($currentIds, []);
        foreach ($currentIds as $id) {
            $aliases[$id] = [$id];
        }
        if ($currentIds === []) {
            return $aliases;
        }
        $rootsByCurrent = $this->publishedLearnerEntities($entityType)
            ->whereIn('entities.revision_entity_id', $currentIds)
            ->pluck('entities.learner_root_entity_id', 'entities.revision_entity_id')
            ->mapWithKeys(fn ($root, $current): array => [(int) $current => (int) $root]);
        if ($rootsByCurrent->isEmpty()) {
            return $aliases;
        }
        $currentByRoot = $rootsByCurrent->flip();
        $this->publishedLearnerEntities($entityType)
            ->whereIn('entities.learner_root_entity_id', $rootsByCurrent->values())
            ->get(['entities.learner_root_entity_id', 'entities.source_entity_id', 'entities.revision_entity_id'])
            ->each(function ($row) use (&$aliases, $currentByRoot): void {
                $current = (int) $currentByRoot->get((int) $row->learner_root_entity_id);
                if (! $current) {
                    return;
                }
                $aliases[$current][] = (int) $row->source_entity_id;
                $aliases[$current][] = (int) $row->revision_entity_id;
            });
        foreach ($aliases as $current => $ids) {
            $aliases[$current] = array_values(array_unique($ids));
        }

        return $aliases;
    }

    /**
     * The reload contract for a project read or submitted against an archived
     * course revision, or null while its course is the live publication.
     *
     * @return array{course_id:int,source_project_id:int,current_project_id:?int,current_section_id:?int,published_revision:int,reload_endpoint:string}|null
     */
    public function projectRevisionChange(Project $project): ?array
    {
        $course = $project->getRelationValue('section')?->course;
        if (! $course || ! $course->is_coming_soon) {
            return null;
        }
        $revision = $this->activeArchiveForCourse($course);
        if (! $revision) {
            return null;
        }

        return DB::transaction(function () use ($project, $revision): array {
            // Resolve mapping, ownership and version from one publication.
            // Otherwise a second publish can move the mapped project into an
            // archive during this read and falsely present it as deleted.
            $canonical = $revision->canonicalCourse()->sharedLock()->firstOrFail();
            $currentProjectId = $this->currentEntityId(Project::class, (int) $project->id);
            $currentProject = $currentProjectId
                ? Project::query()->find($currentProjectId)
                : null;
            $currentSection = $currentProject?->getRelationValue('section');
            // A chain can end at an intermediate archive when a later publish
            // deletes/retypes the project. Only a surviving canonical owner is a
            // draft-review destination; this identity does not grant access to it.
            if (! $currentSection || (int) $currentSection->course_id !== (int) $canonical->id) {
                $currentProject = null;
                $currentSection = null;
            }

            return [
                'course_id' => (int) $canonical->id,
                'source_project_id' => (int) $project->id,
                'current_project_id' => $currentProject ? (int) $currentProject->id : null,
                'current_section_id' => $currentSection ? (int) $currentSection->id : null,
                'published_revision' => $canonical->publishedRevision(),
                'reload_endpoint' => "/api/v1/courses/{$canonical->id}/details",
            ];
        }, 3);
    }

    public function currentEntityId(string $entityType, int $historicalId): ?int
    {
        $current = $historicalId;
        $visited = [$current => true];
        while (true) {
            $next = DB::table('course_authoring_revision_entities as entities')
                ->join('course_authoring_revisions as revisions', 'revisions.id', '=', 'entities.course_authoring_revision_id')
                ->where('entities.entity_type', $entityType)
                ->where('entities.survives_publish', true)
                ->where('entities.source_entity_id', $current)
                ->where('revisions.status', CourseAuthoringRevision::ARCHIVED)
                ->orderByDesc('revisions.id')
                ->value('entities.revision_entity_id');
            if (! $next || isset($visited[(int) $next])) {
                break;
            }
            $current = (int) $next;
            $visited[$current] = true;
        }

        return $current === $historicalId ? null : $current;
    }

    /** Current published identity for a membership column inside a larger read query. */
    public function currentLearnerEntitySubquery(string $entityType, string $column): Builder
    {
        $root = $this->publishedLearnerEntities($entityType)
            ->select('entities.learner_root_entity_id')
            ->where(fn ($ids) => $ids->whereColumn('entities.source_entity_id', $column)
                ->orWhereColumn('entities.revision_entity_id', $column))
            ->limit(1);

        return $this->publishedLearnerEntities($entityType)
            ->select('entities.revision_entity_id')
            ->where('entities.learner_root_entity_id', '=', $root)
            ->orderByDesc('revisions.published_authoring_version')
            ->limit(1);
    }

    private function publishedLearnerEntities(string $entityType): Builder
    {
        return DB::table('course_authoring_revision_entities as entities')
            ->join('course_authoring_revisions as revisions', 'revisions.id', '=', 'entities.course_authoring_revision_id')
            ->where('entities.entity_type', $entityType)
            ->where('entities.carries_learner_state', true)
            ->where('revisions.status', CourseAuthoringRevision::ARCHIVED);
    }

    /** @param iterable<int> $historicalIds @return array<int,int> input => current */
    public function currentLearnerEntityMap(string $entityType, iterable $historicalIds): array
    {
        $origins = collect($historicalIds)->map(fn ($id): int => (int) $id)
            ->filter()->unique()->values()->all();
        $resolved = array_combine($origins, $origins) ?: [];
        if ($origins === []) {
            return $resolved;
        }
        $rows = $this->publishedLearnerEntities($entityType)
            ->where(function ($ids) use ($origins): void {
                $ids->whereIn('entities.source_entity_id', $origins)
                    ->orWhereIn('entities.revision_entity_id', $origins);
            })
            ->get(['entities.learner_root_entity_id', 'entities.source_entity_id', 'entities.revision_entity_id']);
        $rootByInput = [];
        $wanted = array_fill_keys($origins, true);
        foreach ($rows as $row) {
            $root = (int) $row->learner_root_entity_id;
            if (isset($wanted[(int) $row->source_entity_id])) {
                $rootByInput[(int) $row->source_entity_id] = $root;
            }
            if (isset($wanted[(int) $row->revision_entity_id])) {
                $rootByInput[(int) $row->revision_entity_id] = $root;
            }
        }
        if ($rootByInput === []) {
            return $resolved;
        }
        $latestByRoot = $this->publishedLearnerEntities($entityType)
            ->whereIn('entities.learner_root_entity_id', array_values(array_unique($rootByInput)))
            ->orderByDesc('revisions.published_authoring_version')
            ->get(['entities.learner_root_entity_id', 'entities.revision_entity_id'])
            ->unique('learner_root_entity_id')
            ->pluck('revision_entity_id', 'learner_root_entity_id');
        foreach ($rootByInput as $input => $root) {
            $resolved[$input] = (int) $latestByRoot->get($root, $input);
        }

        return $resolved;
    }
}
