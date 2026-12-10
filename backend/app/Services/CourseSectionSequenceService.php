<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\CourseModule;
use App\Models\CourseSection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

final class CourseSectionSequenceService
{
    private const LEARNING_TYPES = ['lesson', 'project'];

    private const SIBLING_ORDER = [['order', 'asc'], ['id', 'asc']];

    /**
     * @template T
     *
     * @param  Collection<array-key, T>  $siblings
     * @return Collection<int, T>
     */
    public function orderedSiblings(Collection $siblings): Collection
    {
        return $siblings->sortBy(self::SIBLING_ORDER)->values();
    }

    /**
     * @param  Builder<CourseSection>  $sections
     * @return Builder<CourseSection>
     */
    public function orderJoinedSections(Builder $sections): Builder
    {
        foreach (['modules', 'course_sections'] as $table) {
            foreach (self::SIBLING_ORDER as [$column, $direction]) {
                $sections->orderBy("{$table}.{$column}", $direction);
            }
        }

        return $sections;
    }

    /**
     * The published learner map is the ordered module graph. A second flat
     * Course::sections graph can drift from it and must not be presented as a
     * parallel source of lock or progress state.
     */
    public function fromModules(Collection $modules): Collection
    {
        return $this->orderedSiblings($modules)
            ->flatMap(fn (CourseModule $module): Collection => $module->relationLoaded('sections')
                ? $this->orderedSiblings($module->sections)
                : collect())
            ->values();
    }

    /** Only reels and crossing projects take part in course progression. */
    public function learning(Collection $sections, bool $projectsEnabled = true): Collection
    {
        return $this->ordered(
            $sections->filter(
                fn ($section): bool => $section->getSectionType() === 'lesson'
                    || ($projectsEnabled && $section->getSectionType() === 'project')
            )
        );
    }

    /** Preserve canonical ordering while removing steps outside a captured plan. */
    public function forProjectsPolicy(Collection $sections, bool $projectsEnabled): Collection
    {
        return $projectsEnabled ? $sections : $sections
            ->reject(fn ($section): bool => $section->getSectionType() === 'project')
            ->values();
    }

    /**
     * Order a multi-course read with one module-order query.
     *
     * @return Collection<int,Collection<int,mixed>> keyed by course id
     */
    public function learningByCourse(Collection $sections): Collection
    {
        $learning = $sections->filter(
            fn ($section): bool => in_array(
                $section->getSectionType(),
                self::LEARNING_TYPES,
                true
            )
        );
        $moduleOrders = CourseModule::query()
            ->whereIn(
                'id',
                $learning->pluck('module_id')->filter()->map(
                    fn ($id): int => (int) $id
                )->unique()
            )
            ->pluck('order', 'id');

        return $learning
            ->groupBy('course_id')
            ->map(fn (Collection $courseSections): Collection => $this->orderedWithModuleOrders($courseSections, $moduleOrders)
            );
    }

    /**
     * Section order is local to a module, so module order always comes first.
     */
    public function ordered(Collection $sections): Collection
    {
        $moduleIds = $sections->pluck('module_id')->filter()->map(fn ($id): int => (int) $id)->unique();
        if ($sections->contains(fn ($section): bool => $section->module_id === null)) {
            throw new \LogicException('Every learning section must belong to a course module.');
        }

        $moduleOrders = CourseModule::query()
            ->whereIn('id', $moduleIds)
            ->pluck('order', 'id');

        return $this->orderedWithModuleOrders($sections, $moduleOrders);
    }

    private function orderedWithModuleOrders(
        Collection $sections,
        Collection $moduleOrders
    ): Collection {
        // Batch reads share the module-order map across courses. Extra modules
        // from another course are valid; only a referenced missing one is not.
        if ($sections->contains(fn ($section): bool => ! $moduleOrders->has($section->module_id))) {
            throw new \LogicException('A learning section references a missing course module.');
        }

        return $sections->sortBy(fn ($section): array => [
            (int) $moduleOrders->get($section->module_id),
            (int) $section->module_id,
            (int) $section->order,
            (int) $section->id,
        ])->values();
    }
}
