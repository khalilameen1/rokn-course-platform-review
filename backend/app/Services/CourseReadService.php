<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Course;
use App\Models\CourseEnrollment;
use App\Models\Lesson;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\Cache;
use Throwable;

final readonly class CourseReadService
{
    /**
     * Public social proof only. Keyed by the catalogue revision, which every
     * Eloquent enrollment write bumps (InvalidatesCourseCatalogue), exactly
     * like the catalogue pages that show the same count. The TTL bounds lag
     * from time-based expiry and raw writes that skip model events.
     */
    private const ENROLLMENT_COUNT_TTL_SECONDS = 60;

    public function __construct(
        private CourseDurationService $duration,
        private CourseEntitlementService $courseAccess,
        private CourseCatalogueQueryService $catalogue,
        private CoursePlanUpgradeEligibilityService $upgrades
    ) {}

    /**
     * @return array{course: Course, entitlement: array<string,mixed>, enrollment: CourseEnrollment|null}
     */
    public function detailedCourse(int $courseId, ?User $user): array
    {
        $resolution = $user
            ? $this->courseAccess->resolveEntitlement((int) $user->id, $courseId)
            : [
                'entitlement' => [
                    'has_learning_access' => false,
                    'access_type' => 'none',
                    'chat_available' => false,
                    'certificate_available' => false,
                    'plan_code' => null,
                    'plan_name' => null,
                    'project_feedback_level' => 'pass_only',
                ],
                'enrollment' => null,
            ];
        $access = $resolution['entitlement'];
        $mayReadPrivateCourse = (bool) ($access['has_learning_access'] ?? false);
        $course = $this->loadDetailedCourse($courseId, ! $mayReadPrivateCourse);

        $enrollment = (bool) $access['has_learning_access']
            ? $resolution['enrollment']
            : null;
        $access['certificate_upgrade_available'] = $enrollment !== null
            && ! $access['certificate_available']
            && $this->upgrades->availablePlans($course, $enrollment, 'certificate')->isNotEmpty();

        return [
            'course' => $course,
            'entitlement' => $access,
            'enrollment' => $enrollment,
        ];
    }

    /** Draft override for the authenticated dashboard only; presentation is shared. */
    public function detailedCourseForAdminPreview(int $courseId): Course
    {
        return $this->loadDetailedCourse($courseId, false, true);
    }

    /**
     * @template T of array
     *
     * @param  Closure():T  $read
     * @return array{changed:bool,revision:int|null,data:T|null}
     */
    public function readStablePublishedPayload(int $courseId, Closure $read): array
    {
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $publication = $this->publishedCourseState($courseId);
            $payload = $read();
            $current = $this->publishedCourseState($courseId);

            if (
                $current !== null
                && $publication === $current
                && (int) ($payload['published_revision'] ?? -1) === $current['revision']
            ) {
                return [
                    'changed' => false,
                    'revision' => $current['revision'],
                    'data' => $payload,
                ];
            }
        }

        return [
            'changed' => true,
            'revision' => $this->publishedCourseState($courseId)['revision'] ?? null,
            'data' => null,
        ];
    }

    /** @return array{revision: int, listed: bool, coming_soon: bool}|null */
    private function publishedCourseState(int $courseId): ?array
    {
        $course = Course::query()->find($courseId, [
            'id',
            'authoring_version',
            'last_published_authoring_version',
            'is_catalog_visible',
            'is_coming_soon',
        ]);
        if (! $course) {
            return null;
        }

        // Unlisting changes discovery while retaining the learner revision.
        return [
            'revision' => max(0, $course->publishedRevision()),
            'listed' => (bool) $course->is_catalog_visible,
            'coming_soon' => (bool) $course->is_coming_soon,
        ];
    }

    private function loadDetailedCourse(
        int $courseId,
        bool $publicOnly = false,
        bool $adminPreview = false
    ): Course {
        $query = Course::query();
        if ($publicOnly) {
            $query = $this->catalogue->constrainPublic($query);
        } elseif (! $adminPreview) {
            $query->publishedForLearning();
        }

        $course = $query
            ->scopes('withPublicTeachingTeam')
            ->withCount(['ratings', 'sections'])
            ->withAvg('ratings', 'rating')
            ->with([
                'photo',
                'grade',
                'coursePath',
                'classifications',
                'activePdfs',
                'accessPlans' => fn ($plans) => $plans->where('is_active', true),
                'modules' => function ($modules): void {
                    $modules->with([
                        'sections' => function ($sections): void {
                            $sections->with('sectionable')->orderBy('order');
                        },
                    ])->orderBy('order');
                },
            ])->findOrFail($courseId);
        $course->setAttribute(
            'active_enrollments_count',
            $this->publicActiveEnrollmentCount($course)
        );
        $this->loadLessonMediaState($course);
        $this->duration->attach($course);

        return $course;
    }

    /**
     * @return array{course: Course|null, enrollment: CourseEnrollment|null, access_type: string}
     */
    public function progressCourse(int $userId, int $courseId): array
    {
        $resolution = $this->courseAccess->resolveEntitlement($userId, $courseId);
        $entitlement = $resolution['entitlement'];
        $enrollment = $entitlement['has_learning_access']
            ? $resolution['enrollment']
            : null;

        if (! $enrollment) {
            Course::query()->publishedForLearning()->findOrFail($courseId, ['id']);

            return [
                'course' => null,
                'enrollment' => null,
                'access_type' => 'none',
            ];
        }

        $course = Course::with([
            'modules' => fn ($modules) => $modules
                ->with(['sections' => fn ($sections) => $sections->orderBy('order')])
                ->orderBy('order'),
        ])->publishedForLearning()->findOrFail($courseId);

        return [
            'course' => $course,
            'enrollment' => $enrollment,
            'access_type' => (string) $entitlement['access_type'],
        ];
    }

    /**
     * Course::activeEnrollments() checks every enrollment's user row. Counting
     * it on every details view is unnecessary for a display number, so it is
     * cached per course and catalogue revision, and read directly when the
     * cache is unavailable.
     */
    private function publicActiveEnrollmentCount(Course $course): int
    {
        $count = fn (): int => $course->activeEnrollments()->count();

        try {
            return (int) Cache::remember(
                'course:active-enrollments:v1:'.$this->catalogue->revision().':'.(int) $course->id,
                self::ENROLLMENT_COUNT_TTL_SECONDS,
                $count
            );
        } catch (Throwable) {
            return $count();
        }
    }

    private function loadLessonMediaState(Course $course): void
    {
        $moduleSections = new EloquentCollection(
            $course->modules
                ->flatMap(fn ($module) => $module->sections)
                ->all()
        );
        $moduleSections->loadMorph('sectionable', [
            Lesson::class => ['mediaState'],
        ]);
    }
}
