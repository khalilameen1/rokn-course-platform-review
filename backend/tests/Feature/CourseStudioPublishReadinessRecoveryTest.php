<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Pages\CourseCatalogue;
use App\Http\Middleware\RequireAdminMfa;
use App\Models\AdminAuditLog;
use App\Models\Classification;
use App\Models\Course;
use App\Models\CourseAccessPlan;
use App\Models\CourseAuthoringRevision;
use App\Models\Lesson;
use App\Models\LessonMediaState;
use App\Models\NotificationCampaign;
use App\Models\User;
use App\Services\CoursePlanAuthoringService;
use App\Services\CoursePublishingService;
use App\Services\CourseStagedAuthoringService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class CourseStudioPublishReadinessRecoveryTest extends TestCase
{
    use RefreshDatabase;

    public function test_readiness_rejection_reports_the_draft_that_was_actually_saved(): void
    {
        [$canonical, $draft] = $this->readyPublishedCourseAndDraft();
        $version = (int) $draft->authoring_version;

        $response = $this->withHeader('Accept', 'application/json')
            ->post(route('admin.courses.update', $draft), [
                '_method' => 'PATCH',
                'authoring_version' => $version,
                'publishing_intent' => 'publish',
                'name_ar' => 'عنوان المسودة المعدل',
                'description_ar' => '',
            ]);

        // The outer editor save committed even though the publication audit
        // rejected the now-empty description. Learners still own the old graph.
        self::assertSame('عنوان المسودة المعدل', $draft->fresh()->name_ar);
        self::assertSame($version + 1, (int) $draft->fresh()->authoring_version);
        self::assertSame('الكورس المنشور', $canonical->fresh()->name_ar);
        self::assertSame('وصف الكورس المنشور', $canonical->fresh()->description_ar);
        self::assertSame(4, (int) $canonical->fresh()->authoring_version);
        self::assertTrue(CourseAuthoringRevision::query()
            ->where('revision_course_id', $draft->id)
            ->where('status', CourseAuthoringRevision::DRAFT)->exists());

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('saved', true)
            ->assertJsonPath('published', false)
            ->assertJsonPath('status', 'not_ready')
            ->assertJsonPath('authoring_version', $version + 1)
            ->assertJsonPath('course.id', $draft->id)
            ->assertJsonPath('course.authoring_version', $version + 1)
            ->assertJsonPath('issues', ['أضف وصفًا مختصرًا يوضح نتيجة الكورس.']);
        Http::assertNothingSent();
    }

    public function test_correcting_the_rejected_publish_uses_the_acknowledged_version_without_a_false_conflict(): void
    {
        [$canonical, $draft] = $this->readyPublishedCourseAndDraft();
        $version = (int) $draft->authoring_version;
        $rejected = $this->patchJson(route('admin.courses.update', $draft), [
            'authoring_version' => $version,
            'publishing_intent' => 'publish',
            'description_ar' => '',
        ]);

        // The real studio only advances when its response includes a confirmed
        // version. A plain 422 leaves the previously rendered version in place.
        $visibleVersion = (int) ($rejected->json('authoring_version') ?? $version);
        $this->patchJson(route('admin.courses.update', $draft), [
            'authoring_version' => $visibleVersion,
            'publishing_intent' => 'publish',
            'description_ar' => 'الوصف المصحح قبل النشر',
        ])->assertOk()
            ->assertJsonPath('saved', true)
            ->assertJsonPath('published', true)
            ->assertJsonPath('course.id', $canonical->id);

        self::assertSame('الوصف المصحح قبل النشر', $canonical->fresh()->description_ar);
        self::assertTrue(CourseAuthoringRevision::query()
            ->where('revision_course_id', $draft->id)
            ->where('status', CourseAuthoringRevision::ARCHIVED)->exists());
        Http::assertNothingSent();
    }

    public function test_publishing_to_hidden_records_the_canonical_catalogue_change(): void
    {
        [$canonical, $draft] = $this->readyPublishedCourseAndDraft();
        $moderator = auth('web')->id();

        $this->patchJson(route('admin.courses.update', $draft), [
            'authoring_version' => (int) $draft->authoring_version,
            'publishing_intent' => 'publish',
            'is_catalog_visible' => false,
        ])->assertOk()
            ->assertJsonPath('published', true)
            ->assertJsonPath('course.id', $canonical->id);

        self::assertFalse($canonical->fresh()->is_catalog_visible);
        $entry = AdminAuditLog::query()->where('event', 'admin.courses.update')->sole();
        self::assertSame((int) $moderator, (int) $entry->causer_id);
        self::assertContains([
            'subject' => 'Course',
            'id' => (string) $canonical->id,
            'event' => 'updated',
            'old' => ['is_catalog_visible' => true],
            'attributes' => ['is_catalog_visible' => false],
        ], $entry->getExtraProperty('changes') ?? []);
    }

    public function test_real_publication_version_conflicts_are_not_reported_as_readiness_warnings(): void
    {
        [$canonical, $draft] = $this->readyPublishedCourseAndDraft();
        $version = (int) $draft->authoring_version;
        $canonical->forceFill(['authoring_version' => 5])->saveQuietly();

        $this->patchJson(route('admin.courses.update', $draft), [
            'authoring_version' => $version,
            'publishing_intent' => 'publish',
            'name_ar' => 'تعديل قبل اكتشاف نسخة منشورة أحدث',
        ])->assertConflict()->assertJsonValidationErrors('authoring_version')
            ->assertJsonMissing(['status' => 'not_ready']);

        // This conflict is genuinely between two publication generations and
        // still requires the editor to reconcile, unlike a readiness failure.
        self::assertSame($version + 1, (int) $draft->fresh()->authoring_version);
        self::assertSame('الكورس المنشور', $canonical->fresh()->name_ar);
    }

    public function test_input_validation_before_save_remains_an_unsaved_422(): void
    {
        [, $draft] = $this->readyPublishedCourseAndDraft();
        $version = (int) $draft->authoring_version;
        $this->patchJson(route('admin.courses.update', $draft), [
            'authoring_version' => $version,
            'publishing_intent' => 'publish',
            'name_ar' => '',
        ])->assertUnprocessable()->assertJsonValidationErrors('name_ar');

        self::assertSame($version, (int) $draft->fresh()->authoring_version);
        self::assertSame('الكورس المنشور', $draft->fresh()->name_ar);
    }

    public function test_html_studio_returns_to_the_saved_draft_with_its_readiness_issues(): void
    {
        [$canonical, $draft] = $this->readyPublishedCourseAndDraft();
        $version = (int) $draft->authoring_version;
        $this->post(route('admin.courses.update', $draft), [
            '_method' => 'PATCH',
            'authoring_version' => $version,
            'publishing_intent' => 'publish',
            'description_ar' => '',
        ])->assertRedirect(route('admin.courses.show', $draft))
            ->assertSessionHas('publishing_issues', ['أضف وصفًا مختصرًا يوضح نتيجة الكورس.']);

        self::assertSame($version + 1, (int) $draft->fresh()->authoring_version);
        self::assertSame('وصف الكورس المنشور', $canonical->fresh()->description_ar);
    }

    public function test_hidden_visibility_intent_survives_reload_and_partial_save_before_publication(): void
    {
        [$canonical, $draft] = $this->readyPublishedCourseAndDraft();
        $version = $this->patchJson(route('admin.courses.update', $draft), [
            'authoring_version' => $draft->authoring_version,
            'publishing_intent' => 'save',
            'is_catalog_visible' => false,
        ])->assertOk()->assertJsonPath('published', false)->json('authoring_version');
        self::assertTrue($canonical->fresh()->is_catalog_visible);
        self::assertFalse($draft->fresh()->is_catalog_visible);

        $version = $this->patchJson(route('admin.courses.update', $draft), [
            'authoring_version' => $version,
            'name_ar' => 'تعديل مستقل',
        ])->assertOk()->json('authoring_version');
        $studio = $this->get(route('admin.courses.show', $canonical))->assertOk()
            ->assertViewHas('catalogVisibilityDefault', false);
        $document = new \DOMDocument;
        @$document->loadHTML('<?xml encoding="utf-8" ?>'.$studio->getContent());
        $checkbox = (new \DOMXPath($document))->query('//input[@type="checkbox" and @name="is_catalog_visible"]');
        self::assertSame(1, $checkbox->length);
        self::assertFalse($checkbox->item(0)->hasAttribute('checked'));
        $this->patchJson(route('admin.courses.update', $draft), [
            'authoring_version' => $version,
            'publishing_intent' => 'publish',
        ])->assertOk()->assertJsonPath('course.publishing_status', 'unlisted');
        self::assertFalse($canonical->fresh()->is_catalog_visible);
        self::assertTrue($canonical->fresh()->isPublishedForLearning());
        $this->get(CourseCatalogue::getUrl(['state' => 'archived']))->assertOk()
            ->assertSee('تعديل مستقل')->assertSee('منشور للطلاب · مخفي من الاكتشاف')
            ->assertDontSee('إجمالي العملات')->assertDontSee('استعادة');
        $this->deleteJson(route('admin.courses.destroy', $canonical), [
            'authoring_version' => $canonical->fresh()->authoring_version,
        ])->assertForbidden();
    }

    public static function parentUrls(): array
    {
        return ['canonical studio URL' => [false], 'draft studio URL' => [true]];
    }

    #[DataProvider('parentUrls')]
    public function test_section_receipt_and_old_links_resolve_after_publication_without_opening_a_draft(bool $draftUrl): void
    {
        [$canonical, $draft] = $this->readyPublishedCourseAndDraft();
        $parent = $draftUrl ? $draft : $canonical;
        $intent = (string) Str::uuid();
        $version = $this->postJson(route('admin.courses.sections.store', $parent), [
            'authoring_request_id' => $intent, 'authoring_version' => $draft->authoring_version,
            'module_id' => $draft->modules()->sole()->id, 'section_type' => 'project',
            'title_ar' => 'مشروع الإعلان', 'project_requirements_ar' => 'صمم الإعلان',
            'project_submission_types' => ['text'],
        ])->assertOk()->json('authoring_version');
        $receipt = route('admin.courses.sections.create-intents.show', [$parent, $intent]);
        $this->getJson($receipt)->assertOk()->assertJsonPath('state', 'completed')
            ->assertJsonPath('receipt_authoring_version', $version);

        $this->patchJson(route('admin.courses.update', $draft), [
            'authoring_version' => $version,
            'publishing_intent' => 'publish',
            'name_ar' => 'النسخة بعد النشر',
        ])->assertOk()->assertJsonPath('published', true);

        $this->getJson($receipt)->assertOk()->assertJsonPath('state', 'superseded')->assertJsonMissingPath('section');
        $this->get(route('admin.courses.show', $draft))->assertOk()
            ->assertViewHas('course', fn (Course $course): bool => $course->is($canonical))
            ->assertSee('اضغط بدء تعديل الكورس في بطاقة حالة الكورس')
            ->assertDontSee('حفظ المسودة');
        $this->get(route('admin.courses.student-preview', $draft))->assertOk()
            ->assertViewHas('previewCourse', fn (Course $course): bool => $course->is($canonical))
            ->assertViewHas('isWorkingDraftPreview', false);
        $this->get(route('admin.courses.certificate-preview', $draft))->assertOk()
            ->assertViewHas('previewCourse', fn (Course $course): bool => $course->is($canonical));
        $module = $canonical->modules()->sole();
        $section = $module->sections()->where('section_type', 'project')->sole();
        $this->get(route('admin.courses.sections.edit', [$canonical, $section]))
            ->assertRedirect(route('admin.courses.show', $canonical));
        $this->patchJson(route('admin.courses.update', $draft), [
            'authoring_version' => $version, 'name_ar' => 'تعديل قديم',
        ])->assertConflict();

        self::assertDatabaseCount('course_authoring_revisions', 1);
        self::assertDatabaseCount('courses', 2);
        self::assertSame('النسخة بعد النشر', $canonical->fresh()->name_ar);
    }

    public function test_an_announced_card_can_be_edited_hidden_and_reshown_without_releasing_lessons(): void
    {
        [$canonical, $draft] = $this->readyPublishedCourseAndDraft(announced: true);
        $canonical->sections()->delete();
        $draft->sections()->delete();
        Storage::disk('public')->put('courses/announcement-cover.jpg', 'new cover bytes');
        $draft->allPhotos()->sole()->update(['path' => 'courses/announcement-cover.jpg']);
        $save = fn (array $fields) => $this->patchJson(route('admin.courses.update', $canonical), $fields + [
            'authoring_version' => $draft->fresh()->authoring_version, 'publishing_intent' => 'save',
        ]);
        $card = fn () => collect($this->getJson('/api/v1/courses/list')->assertOk()->json('data.courses'))->firstWhere('id', $canonical->id);

        $save(['is_catalog_visible' => true, 'name_ar' => 'قريبًا بعنوان جديد'])
            ->assertOk()->assertJsonPath('published', false);
        self::assertNotNull($card());
        self::assertSame('قريبًا بعنوان جديد', $canonical->fresh()->name_ar);
        self::assertSame('courses/announcement-cover.jpg', $canonical->photo()->sole()->path);
        $save(['is_catalog_visible' => true, 'description_ar' => ''])
            ->assertOk()->assertJsonPath('status', 'catalog_changes_not_ready');
        self::assertSame('وصف الكورس المنشور', $canonical->fresh()->description_ar);

        $save(['is_catalog_visible' => false])->assertOk()->assertJsonPath('course.id', $draft->id);
        self::assertNull($card());
        $save(['is_catalog_visible' => true, 'description_ar' => 'البطاقة بعد التصحيح'])
            ->assertOk()->assertJsonPath('course.id', $draft->id);
        self::assertNotNull($card());
        self::assertSame('البطاقة بعد التصحيح', $canonical->fresh()->description_ar);
        self::assertFalse($canonical->fresh()->isPublishedForLearning());
        self::assertFalse($draft->fresh()->is_catalog_visible);
        self::assertDatabaseCount('course_authoring_revisions', 1);
        self::assertDatabaseCount('notification_campaigns', 0);
    }

    public static function firstPublicationVisibility(): array
    {
        return ['visible launch' => [true], 'hidden launch' => [false]];
    }

    #[DataProvider('firstPublicationVisibility')]
    public function test_first_publication_of_an_announced_course_uses_the_new_course_audience_only_if_visible(bool $visible): void
    {
        Queue::fake();
        [$canonical, $draft] = $this->readyPublishedCourseAndDraft(announced: true);
        $this->patchJson(route('admin.courses.update', $draft), [
            'authoring_version' => $draft->authoring_version,
            'publishing_intent' => 'publish', 'is_catalog_visible' => $visible,
        ])->assertOk()->assertJsonPath('published', true);
        self::assertTrue($canonical->fresh()->isPublishedForLearning());
        self::assertSame($visible, $canonical->fresh()->is_catalog_visible);
        if ($visible) {
            $campaign = NotificationCampaign::query()->sole();
            self::assertSame('new_course', $campaign->notification_type);
            self::assertSame('not_enrolled', $campaign->audience);
        } else {
            self::assertDatabaseCount('notification_campaigns', 0);
        }
    }

    public function test_archiving_an_announced_course_closes_its_active_draft_slot(): void
    {
        [$canonical, $draft] = $this->readyPublishedCourseAndDraft(announced: true);
        $this->flushSession();
        $this->actingAs(User::query()->forceCreate(['role' => 'admin', 'active' => true]), 'web');
        $this->delete(route('admin.courses.destroy', $canonical), [
            'authoring_version' => $canonical->authoring_version,
        ])->assertRedirect();
        self::assertSoftDeleted($canonical);
        self::assertDatabaseHas('course_authoring_revisions', [
            'revision_course_id' => $draft->id, 'status' => CourseAuthoringRevision::ARCHIVED, 'active_slot' => null,
        ]);
        $this->patchJson(route('admin.courses.update', $draft), [
            'authoring_version' => $draft->authoring_version, 'name_ar' => 'تعديل من صفحة مفتوحة',
        ])->assertConflict();
    }

    /** @return array{Course, Course} */
    private function readyPublishedCourseAndDraft(bool $announced = false): array
    {
        Http::preventStrayRequests();
        Http::fake();
        Storage::fake('public');
        $this->withoutMiddleware(RequireAdminMfa::class);
        $moderator = (new User)->forceFill([
            'name_ar' => 'محرر الاستوديو', 'email' => 'studio-readiness@example.test',
            'role' => 'moderator', 'active' => true,
        ]);
        $moderator->save();
        $teacher = (new User)->forceFill([
            'name_ar' => 'المحاضر', 'email' => 'studio-teacher@example.test',
            'role' => 'teacher', 'active' => true,
        ]);
        $teacher->save();
        $canonical = (new Course)->forceFill([
            'tenant_id' => 1, 'name_ar' => 'الكورس المنشور',
            'description_ar' => 'وصف الكورس المنشور', 'price' => 800,
            'is_coming_soon' => $announced, 'is_catalog_visible' => true,
            'is_main_course' => false, 'attachment_prompt_enabled' => false,
            'authoring_version' => 4, 'last_published_authoring_version' => $announced ? null : 4,
            'published_at' => $announced ? null : now(), 'certificate_text_template_key' => 'completion',
        ]);
        $canonical->save();
        $canonical->teachers()->attach($teacher->id);
        $classification = Classification::query()->create(['name_ar' => 'التصنيف', 'name_en' => 'Category']);
        $canonical->classifications()->attach($classification->id);
        Storage::disk('public')->put('courses/ready-cover.jpg', 'cover bytes');
        $canonical->allPhotos()->create(['path' => 'courses/ready-cover.jpg', 'type' => 'featured']);
        app(CoursePlanAuthoringService::class)->createDefaults($canonical);
        foreach (CourseAccessPlan::codes() as $index => $code) {
            $canonical->accessPlans()->where('code', $code)->update(['price_egp' => 100 * ($index + 1)]);
        }
        $module = $canonical->modules()->create(['title_ar' => 'الوحدة', 'order' => 1]);
        $guid = '33333333-3333-4333-8333-333333333333';
        $lesson = Lesson::query()->create([
            'list_id' => $canonical->id, 'title_ar' => 'المقطع',
            'video_source_type' => 'bunny', 'bunny_video_id' => $guid,
        ]);
        LessonMediaState::query()->create([
            'lesson_id' => $lesson->id, 'provider' => 'bunny', 'provider_media_id' => $guid,
            'status' => 'ready', 'duration_seconds' => 60,
            'integrity_status' => 'healthy', 'last_reconciled_at' => now(),
        ]);
        $canonical->sections()->create([
            'title_ar' => 'المقطع', 'module_id' => $module->id, 'order' => 1,
            'section_type' => 'lesson', 'sectionable_type' => Lesson::class,
            'sectionable_id' => $lesson->id,
        ]);
        $audit = app(CoursePublishingService::class)->audit($canonical->fresh());
        self::assertTrue($audit['ready'], implode('\n', $audit['issues']));
        $draft = app(CourseStagedAuthoringService::class)->draftFor($canonical);
        $audit = app(CoursePublishingService::class)->audit($draft->fresh());
        self::assertTrue($audit['ready'], implode('\n', $audit['issues']));
        $this->actingAs($moderator, 'web');

        return [$canonical, $draft];
    }
}
