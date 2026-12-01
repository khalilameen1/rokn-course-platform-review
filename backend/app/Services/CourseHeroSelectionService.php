<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Course;
use App\Models\CourseAuthoringRevision;
use App\Support\AdminSingletonLock;
use App\Support\DatabaseCapabilities;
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
            $rootQuery = Course::query();
            if (DatabaseCapabilities::hasTable('course_authoring_revisions')) {
                // Drafts and retained archives are implementation copies, not
                // public hero candidates. Touching one here would silently
                // overwrite an unrelated moderator's pending selection.
                $rootQuery->whereNotIn(
                    'id',
                    CourseAuthoringRevision::query()->select('revision_course_id')
                );
            }
            $lockedCourse = (clone $rootQuery)->whereKey($course->getKey())->lockForUpdate()->first();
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

            $eligible = ! $lockedCourse->is_coming_soon && $lockedCourse->is_catalog_visible;
            $targetId = $eligible && $requestedMain ? (int) $lockedCourse->id : null;
            if ($targetId === null) {
                $others = (clone $rootQuery)->where('is_coming_soon', false)
                    ->where('is_catalog_visible', true)->where('id', '<>', $lockedCourse->id);
                $targetId = (clone $others)->where('is_main_course', true)->orderBy('id')->lockForUpdate()->value('id')
                    ?? $others->orderByDesc('id')->lockForUpdate()->value('id')
                    ?? ($eligible ? $lockedCourse->id : null);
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
                $rootCourse->forceFill([
                    'is_main_course' => $shouldBeMain,
                    'authoring_version' => (int) $rootCourse->authoring_version + 1,
                ])->save();
            }
        }, 3);
    }
}
