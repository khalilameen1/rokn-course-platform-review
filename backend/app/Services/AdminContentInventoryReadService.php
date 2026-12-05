<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Course;
use App\Models\CourseAuthoringRevision;
use App\Models\CourseModule;
use App\Models\CourseSection;
use App\Models\Lesson;
use App\Support\AdminStudentSearch;
use Illuminate\Database\Eloquent\Builder;

/** Counts logical courses, not their working copies or retained publication archives. */
final class AdminContentInventoryReadService
{
    /** @return Builder<Course> */
    public function courses(): Builder
    {
        return Course::query()->whereNotIn(
            'courses.id',
            CourseAuthoringRevision::query()->select('revision_course_id')
        );
    }

    /** @return array<int, string> */
    public function searchCourseOptions(string $search, bool $home = false): array
    {
        $query = $this->optionQuery($home);
        if ($search !== '') {
            $pattern = '%'.AdminStudentSearch::escape($search).'%';
            $query->where(fn (Builder $names) => $names->whereRaw("name_ar LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("name_en LIKE ? ESCAPE '!'", [$pattern]));
        }

        return $this->labels($query->limit(50));
    }

    /** @param array<int, int|string> $ids
     * @return array<int, string>
     */
    public function selectedCourseLabels(array $ids, bool $home = false): array
    {
        return $this->labels($this->optionQuery($home)->whereKey($ids));
    }

    public function selectedCourseLabel(mixed $id): ?string
    {
        return filled($id) ? ($this->selectedCourseLabels([$id])[$id] ?? null) : null;
    }

    /** @return Builder<Course> */
    private function optionQuery(bool $home): Builder
    {
        return $this->courses()
            ->when($home, fn (Builder $query) => $query->where('is_catalog_visible', true)->orderBy('home_sort_order'))
            ->orderBy('name_ar')->orderBy('id');
    }

    /** @param Builder<Course> $query
     * @return array<int, string>
     */
    private function labels(Builder $query): array
    {
        return $query->get(['id', 'name_ar', 'name_en'])
            ->mapWithKeys(fn (Course $course): array => [$course->id => (string) $course->title])->all();
    }

    /** @return array{courses:int,modules:int,sections:int,lessons:int,published:int} */
    public function summary(): array
    {
        $courseIds = fn () => $this->courses()->select('courses.id');

        return [
            'courses' => $this->courses()->count(),
            'modules' => CourseModule::query()->whereIn('course_id', $courseIds())->count(),
            'sections' => CourseSection::query()->whereIn('course_id', $courseIds())->count(),
            'lessons' => Lesson::query()->whereIn('list_id', $courseIds())->count(),
            'published' => $this->courses()->where('is_coming_soon', false)->count(),
        ];
    }
}
