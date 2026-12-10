<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Classification;
use App\Models\Course;
use App\Models\CourseEnrollment;
use App\Models\Lesson;
use App\Services\AdminCourseLifecycleService;
use App\Services\CourseCatalogueRevisionService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Support\LearnerCourseApiTestCase;

final class PublicCourseCatalogueTest extends LearnerCourseApiTestCase
{
    public function test_guest_catalogue_is_real_and_bounded(): void
    {
        $classificationId = DB::table('classifications')->insertGetId([
            'name_ar' => 'الأكثر مشاهدة',
            'name_en' => 'Most watched',
            'show_on_home' => true,
            'home_order' => 2,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $laterRow = DB::table('classifications')->insertGetId([
            'name_ar' => 'التصميم',
            'name_en' => 'Design',
            'show_on_home' => true,
            'home_order' => 1,
        ]);
        DB::table('classifications')->insert([
            'name_ar' => 'صف فارغ',
            'name_en' => 'Empty',
            'show_on_home' => true,
        ]);
        for ($index = 1; $index <= 31; $index++) {
            $course = $this->course(['name_ar' => 'كورس '.$index, 'is_main_course' => $index === 1, 'home_sort_order' => $index]);
            DB::table('classification_course')->insert([
                'classification_id' => $index === 31 ? $laterRow : $classificationId,
                'course_id' => $course->id,
            ]);
            $this->addLesson($course);
        }

        $response = $this->withHeader('Accept-Language', 'ar')
            ->getJson('/api/v1/courses/list?per_page=30')
            ->assertOk()
            ->assertJsonPath('success', true);

        self::assertCount(30, $response->json('data.courses'));
        self::assertNotContains($course->id, collect($response->json('data.courses'))->pluck('id')->all());
        self::assertSame([$laterRow, $classificationId], collect($response->json('data.home_rows'))->pluck('id')->all());
        $this->getJson('/api/v1/search/courses?classification_id='.$laterRow)->assertOk()
            ->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.course_id', $course->id);
        $this->getJson('/api/v1/courses/list?page=2&per_page=30')->assertOk()->assertJsonMissingPath('data.home_rows');
    }

    public function test_public_course_list_includes_published_and_announced_coming_soon_only(): void
    {
        $published = $this->course(['name_ar' => 'منشور']);
        $this->addLesson($published);
        $announced = $this->course([
            'name_ar' => 'قريبًا ومُعلن',
            'is_coming_soon' => true,
            'is_catalog_visible' => true,
        ]);
        $hiddenDraft = $this->course([
            'name_ar' => 'مسودة داخلية',
            'is_coming_soon' => true,
            'is_catalog_visible' => false,
        ]);

        $response = $this->getJson('/api/v1/courses/list?per_page=50')
            ->assertOk()
            ->assertJsonPath('success', true);

        $ids = collect($response->json('data.courses'))->pluck('id')->map(fn ($id) => (int) $id);
        self::assertTrue($ids->contains($published->id));
        self::assertTrue($ids->contains($announced->id));
        self::assertFalse($ids->contains($hiddenDraft->id));
    }

    public function test_course_details_follow_live_catalogue_visibility_with_the_same_learner_revision(): void
    {
        $course = $this->course([
            'name_ar' => 'كورس متاح في الكتالوج',
            'is_coming_soon' => false,
            'authoring_version' => 4,
            'last_published_authoring_version' => 4,
            'published_at' => now(),
        ]);
        $this->addLesson($course);
        $student = $this->user();
        $enrollment = CourseEnrollment::query()->forceCreate([
            'tenant_id' => 1,
            'course_id' => $course->id,
            'user_id' => $student->id,
            'is_active' => true,
            'enrolled_at' => now(),
            'access_granted_at' => now(),
        ]);
        $details = "/api/v1/courses/{$course->id}/details";
        $this->getJson($details)->assertOk()->assertJsonPath('data.published_revision', 4);

        $unlisted = false;
        Course::retrieved(function (Course $loaded) use ($course, &$unlisted): void {
            if ($unlisted || ! $loaded->is($course) || ! array_key_exists('sections_count', $loaded->getAttributes())) {
                return;
            }

            $unlisted = true;
            app(AdminCourseLifecycleService::class)->archive($course, (int) $course->authoring_version);
        });

        $this->getJson($details)->assertNotFound();
        self::assertTrue($unlisted);
        self::assertFalse($course->refresh()->is_catalog_visible);
        self::assertSame(4, $course->publishedRevision());
        $this->actingAs($student, 'api')->getJson($details)->assertOk()
            ->assertJsonPath('data.published_revision', 4)
            ->assertJsonPath('data.enrollment.id', $enrollment->id);
    }

    public function test_catalogue_fallback_revision_reads_current_cards_and_rows(): void
    {
        $course = $this->course(['name_ar' => 'أساسيات التصميم']);
        $this->addLesson($course);
        $row = Classification::query()->create([
            'name_ar' => 'الصف الأول',
            'name_en' => 'Initial row',
            'show_on_home' => true,
            'home_order' => 1,
        ]);
        $course->classifications()->attach($row);
        // Hold the revision at the metadata fallback, while the page-cache
        // store still responds and the published data changes.
        Cache::forever('courses:catalog-revision', 1);
        $browse = '/api/v1/courses/list';
        $search = '/api/v1/search/courses?classification_id='.$row->id;
        $this->getJson($browse)->assertOk()
            ->assertJsonPath('data.catalogue_revision', 1)
            ->assertJsonPath('data.courses.0.title', 'أساسيات التصميم')
            ->assertJsonPath('data.home_rows.0.name_ar', 'الصف الأول');
        $this->getJson($search)->assertOk()
            ->assertJsonPath('data.catalogue_revision', 1)
            ->assertJsonPath('data.items.0.title', 'أساسيات التصميم');

        DB::table('courses')->where('id', $course->id)->update(['name_ar' => 'تطبيقات التصميم']);
        DB::table('classifications')->where('id', $row->id)->update(['name_ar' => 'الصف الجديد']);

        $this->getJson($browse)->assertOk()
            ->assertJsonPath('data.catalogue_revision', 1)
            ->assertJsonPath('data.courses.0.title', 'تطبيقات التصميم')
            ->assertJsonPath('data.home_rows.0.name_ar', 'الصف الجديد');
        $this->getJson($search)->assertOk()
            ->assertJsonPath('data.catalogue_revision', 1)
            ->assertJsonPath('data.items.0.title', 'تطبيقات التصميم');
    }

    public function test_only_readiness_changes_retire_the_catalogue_on_media_reconciliation(): void
    {
        $course = $this->course(['name_ar' => 'كورس الفيديو']);
        $this->addLesson($course);
        $lesson = Lesson::query()->where('list_id', $course->id)->sole();
        $guid = (string) str()->uuid();
        $lesson->forceFill([
            'is_opened' => true,
            'video_source_type' => 'bunny',
            'bunny_video_id' => $guid,
        ])->save();
        $state = $lesson->mediaState()->create([
            'provider' => 'bunny',
            'provider_media_id' => $guid,
            'status' => 'ready',
            'integrity_status' => 'healthy',
            'duration_seconds' => 70,
        ]);
        $revisions = app(CourseCatalogueRevisionService::class);
        $before = $revisions->current();
        self::assertFalse($lesson->fresh('mediaState')->hasReadyMediaState());

        $state->update(['last_reconciled_at' => now()->subMinute()]);
        $verified = $revisions->current();
        self::assertGreaterThan($before, $verified);
        self::assertTrue($lesson->fresh('mediaState')->hasReadyMediaState());

        $state->update(['last_reconciled_at' => now()]);
        self::assertSame($verified, $revisions->current());
        self::assertTrue($lesson->fresh('mediaState')->hasReadyMediaState());
        $this->getJson('/api/v1/courses/list')->assertOk()
            ->assertJsonPath('data.catalogue_revision', $verified)
            ->assertJsonPath('data.courses.0.metadata.duration_minutes', 2);

        $state->update(['last_reconciled_at' => null]);
        $unverified = $revisions->current();
        self::assertGreaterThan($verified, $unverified);
        self::assertFalse($lesson->fresh('mediaState')->hasReadyMediaState());
    }

    private function addLesson(Course $course): void
    {
        $module = $course->modules()->create(['title' => 'المحتوى', 'order' => 1]);
        $lesson = Lesson::create(['list_id' => $course->id, 'title' => 'الدرس الأول']);
        $course->sections()->create([
            'module_id' => $module->id,
            'section_type' => 'lesson',
            'sectionable_type' => Lesson::class,
            'sectionable_id' => $lesson->id,
            'title' => $lesson->title,
            'order' => 1,
        ]);
    }
}
