<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Course;
use App\Models\CourseAuthoringRevision;
use App\Support\AdminSingletonLock;
use App\Support\DatabaseCapabilities;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Keeps the single public home hero consistent with course authoring revisions. */
final class CourseHeroSelectionService
{
    public const LOCK = 'course-home-hero';

    public function synchronize(
        Course $course,
        int $expectedAuthoringVersion,
        bool $requestedMain
    ): void {
        DB::transaction(function () use ($course, $expectedAuthoringVersion, $requestedMain): void {
            AdminSingletonLock::acquire(self::LOCK);
            $lockedCourse = $this->rootCourses()->whereKey($course->getKey())->lockForUpdate()->first();
            if (! $lockedCourse) {
                throw ValidationException::withMessages([
                    'is_main_course' => ['لا يمكن اختيار كورس فرعي للواجهة الرئيسية'],
                ]);
            }
            if ((int) $lockedCourse->authoring_version !== $expectedAuthoringVersion) {
                throw ValidationException::withMessages([
                    'authoring_version' => [
                        "تغيّر اختيار الكورس الرئيسي أثناء الحفظ\nأعد تحميل الصفحة قبل المحاولة",
                    ],
                ])->status(409);
            }

            $this->synchronizeWithinTransaction($lockedCourse, $requestedMain, versionAdvanced: false);
        }, 3);
    }

    /** Caller holds the hero lock before taking any course lock. */
    public function synchronizeWithinTransaction(Course $course, bool $requestedMain, bool $versionAdvanced): void
    {
        $rootQuery = $this->rootCourses();
        $eligible = ! $course->trashed() && ! $course->is_coming_soon && $course->is_catalog_visible;
        $targetId = $eligible && $requestedMain ? (int) $course->id : null;
        if ($targetId === null) {
            $others = (clone $rootQuery)->where('is_coming_soon', false)
                ->where('is_catalog_visible', true)->where('id', '<>', $course->id);
            $targetId = (clone $others)->where('is_main_course', true)->orderBy('id')->lockForUpdate()->value('id')
                ?? $others->orderByDesc('id')->lockForUpdate()->value('id')
                ?? ($eligible ? $course->id : null);
        }

        // A caller may have opened a repeatable-read snapshot before acquiring the slot.
        // Locking reads see the previous editor's commit even in that transaction.
        $ids = (clone $rootQuery)->where('is_main_course', true)->lockForUpdate()->pluck('id');
        if ($targetId !== null) {
            $ids->push((int) $targetId);
        }
        foreach (Course::query()->whereKey($ids->unique()->all())->orderBy('id')->lockForUpdate()->get() as $rootCourse) {
            $shouldBeMain = $targetId !== null && (int) $rootCourse->id === (int) $targetId;
            if ((bool) $rootCourse->is_main_course === $shouldBeMain) {
                continue;
            }
            $rootCourse->is_main_course = $shouldBeMain;
            if (! $versionAdvanced || (int) $rootCourse->id !== (int) $course->id) {
                if (! $rootCourse->last_published_authoring_version && $rootCourse->isPublishedForLearning()) {
                    $rootCourse->last_published_authoring_version = (int) $rootCourse->authoring_version;
                }
                $rootCourse->authoring_version++;
            }
            $rootCourse->save();
        }
    }

    /** @return Builder<Course> */
    private function rootCourses(): Builder
    {
        $query = Course::query();
        if (DatabaseCapabilities::hasTable('course_authoring_revisions')) {
            // Working and archived copies never participate in public selection.
            $query->whereNotIn('id', CourseAuthoringRevision::query()->select('revision_course_id'));
        }

        return $query;
    }
}
