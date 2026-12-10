<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Course;
use App\Models\OperatingCostPool;
use App\Models\Setting;
use Illuminate\Database\Eloquent\Builder;

final class AdminOperatingCostReadService
{
    /** @return Builder<OperatingCostPool> */
    public function invoices(): Builder
    {
        return OperatingCostPool::query()->with('course');
    }

    /** @return Builder<Course> */
    public function courses(): Builder
    {
        return app(AdminContentInventoryReadService::class)->courses()->withTrashed();
    }

    public function courseOptions(string $search): array
    {
        $search = trim($search);

        return $this->courses()->when($search !== '', fn (Builder $query) => $query->nameContains($search))
            ->orderBy('name_ar')->orderBy('id')->limit(50)
            ->get(['id', 'name_ar', 'name_en', 'deleted_at'])->mapWithKeys(fn (Course $course): array => [
                $course->id => $this->formatCourseLabel($course),
            ])->all();
    }

    public function courseLabel(mixed $id): ?string
    {
        if ($id === null || $id === '') {
            return null;
        }
        $course = Course::withTrashed()->find($id);

        return $course ? $this->formatCourseLabel($course) : 'كورس سابق';
    }

    private function formatCourseLabel(Course $course): string
    {
        return ($course->title ?? 'كورس سابق').($course->trashed() ? ' — مؤرشف' : '');
    }

    public function settings(): Setting
    {
        return Setting::query()->firstOrNew([]);
    }

    /** @param Builder<OperatingCostPool> $query */
    public function summary(Builder $query): array
    {
        return app(ProviderInvoiceReportService::class)->byStatus($query);
    }
}
