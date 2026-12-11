<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\ClassificationResource\Pages\CreateClassification;
use App\Filament\Resources\ClassificationResource\Pages\EditClassification;
use App\Filament\Resources\ClassificationResource\Pages\ListClassifications;
use App\Http\Middleware\RequireAdminMfa;
use App\Models\Classification;
use App\Models\Course;
use App\Models\CourseAccessPlan;
use App\Models\CourseAuthoringRevision;
use App\Models\CourseModule;
use App\Models\CourseSection;
use App\Models\Lesson;
use App\Models\User;
use App\Services\AdminClassificationAuthoringService;
use App\Services\CourseStagedAuthoringService;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Support\RecordsRowLocks;
use Tests\TestCase;

final class AdminHomeCurationTest extends TestCase
{
    use RecordsRowLocks;
    use RefreshDatabase;

    private User $administrator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->administrator = new User;
        $this->administrator->forceFill([
            'name_ar' => 'مدير المحتوى',
            'email' => 'home-curation@example.test',
            'role' => 'admin',
            'active' => true,
        ])->save();
        $this->withoutMiddleware(RequireAdminMfa::class);
        $this->actingAs($this->administrator, 'web');
        Filament::setCurrentPanel(Filament::getPanel('operations'));
    }

    public function test_a_published_course_can_be_selected_in_more_than_one_home_row(): void
    {
        $course = $this->publishedCourse('كورس مشترك', 20);
        $other = $this->publishedCourse('كورس ثان', 10);

        Livewire::test(CreateClassification::class)->fillForm([
            'name_ar' => 'الأكثر مشاهدة',
            'name_en' => 'Most watched',
            'show_on_home' => true,
            'home_order' => 20,
            'course_ids' => [$course->id, $other->id],
        ])->call('create')->assertHasNoFormErrors();
        Livewire::test(CreateClassification::class)->fillForm([
            'name_ar' => 'اختيارات ركن',
            'name_en' => 'Rokn picks',
            'show_on_home' => true,
            'home_order' => 10,
            'course_ids' => [$course->id],
        ])->call('create')->assertHasNoFormErrors();

        $first = Classification::query()->where('name_en', 'Most watched')->firstOrFail();
        $second = Classification::query()->where('name_en', 'Rokn picks')->firstOrFail();
        self::assertEqualsCanonicalizing(
            [$course->id, $other->id],
            $first->courses()->pluck('courses.id')->all()
        );
        self::assertSame([$course->id], $second->courses()->pluck('courses.id')->all());
        self::assertSame(
            ['Rokn picks', 'Most watched'],
            Classification::query()->orderBy('home_order')->pluck('name_en')->all()
        );

        $catalogue = collect(
            $this->getJson('/api/v1/courses/list?per_page=50')
                ->assertOk()
                ->json('data.courses')
        );
        self::assertSame(
            [$other->id, $course->id],
            $catalogue->pluck('id')->map(fn ($id): int => (int) $id)->all()
        );
        $sharedPayload = $catalogue->firstWhere('id', $course->id);
        $sharedRows = collect($sharedPayload['tags'] ?? [])->sortBy('home_order')->values();
        self::assertSame(
            ['Rokn picks', 'Most watched'],
            $sharedRows->pluck('name_en')->all()
        );
        self::assertSame([10, 20], $sharedRows->pluck('home_order')->all());
    }

    public function test_row_editor_rejects_stale_membership_and_non_public_courses(): void
    {
        $selected = $this->publishedCourse('منشور', 10);
        $newerSelection = $this->publishedCourse('منشور ثان', 20);
        $draft = $this->course('مسودة', true, false, 30);
        $row = Classification::query()->create([
            'name_ar' => 'صف',
            'name_en' => 'Row',
            'show_on_home' => true,
            'home_order' => 10,
        ]);
        $row->courses()->sync([$selected->id]);

        $edit = $this->rowEditor($row);
        $row->courses()->sync([$newerSelection->id]);
        $edit->fillForm(['course_ids' => [$selected->id]])->call('save')->assertNotified('تغير الصف أثناء التعديل');
        self::assertSame([$newerSelection->id], $row->courses()->pluck('courses.id')->all());

        $freshEdit = $this->rowEditor($row);
        $freshEdit->fillForm(['course_ids' => [$draft->id]])->call('save')->assertHasFormErrors(['course_ids.0']);
        self::assertSame([$newerSelection->id], $row->courses()->pluck('courses.id')->all());
    }

    public function test_visible_coming_soon_course_can_be_assigned_to_a_home_row_and_invalidates_cached_tags(): void
    {
        $visible = $this->course('قريبًا مختار', true, true, 10);
        $hidden = $this->course('قريبًا مخفي', true, false, 5);
        $row = Classification::query()->create([
            'name_ar' => 'قريبًا على ركن',
            'name_en' => 'Coming soon',
            'show_on_home' => true,
            'home_order' => 30,
        ]);

        $editor = $this->rowEditor($row);
        $this->assertChoices($editor, $visible, $hidden);

        $before = $this->getJson('/api/v1/courses/list?per_page=50')->assertOk();
        $beforeRevision = (int) $before->json('data.catalogue_revision');
        $beforeCourses = collect($before->json('data.courses'));
        $beforeVisiblePayload = $beforeCourses->firstWhere('id', $visible->id);
        self::assertIsArray($beforeVisiblePayload);
        self::assertSame([], $beforeVisiblePayload['tags']);
        self::assertFalse($beforeCourses->contains('id', $hidden->id));

        // This changes the pivot membership only. The row's own fields remain
        // identical, so the assertion below proves its saved/after-commit
        // invalidation also covers the curated course list.
        $editor->fillForm(['course_ids' => [$visible->id]])->call('save')->assertHasNoFormErrors();

        $after = $this->getJson('/api/v1/courses/list?per_page=50')->assertOk();
        $afterRevision = (int) $after->json('data.catalogue_revision');
        $courses = collect($after->json('data.courses'));
        $visiblePayload = $courses->firstWhere('id', $visible->id);

        self::assertIsArray($visiblePayload);
        self::assertTrue($visiblePayload['is_coming_soon']);
        self::assertSame(10, $visiblePayload['home_sort_order']);
        self::assertGreaterThan($beforeRevision, $afterRevision);
        self::assertSame(['Coming soon'], collect($visiblePayload['tags'])->pluck('name_en')->all());
        self::assertFalse($courses->contains('id', $hidden->id));

        $index = $this->rowList();
        self::assertSame(
            1,
            (int) $index->instance()->getTableRecords()->firstWhere('id', $row->id)->home_courses_count
        );
    }

    public function test_membership_update_locks_courses_then_classification_before_sync(): void
    {
        $requested = $this->publishedCourse('المطلوب', 10);
        $current = $this->publishedCourse('الحالي', 20);
        $row = Classification::query()->create([
            'name_ar' => 'صف متزامن',
            'name_en' => 'Concurrent row',
            'show_on_home' => true,
            'home_order' => 10,
        ]);
        $row->courses()->sync([$current->id]);
        $edit = $this->rowEditor($row);
        $editorVersion = (string) $edit->get('editorVersion');

        $queries = [];
        DB::listen(static function ($query) use (&$queries): void {
            $queries[] = ['sql' => strtolower($query->sql), 'bindings' => $query->bindings];
        });

        $locks = $this->recordLocks(function () use ($row, $requested, $editorVersion): void {
            app(AdminClassificationAuthoringService::class)->update(
                $row,
                [],
                [$requested->id],
                $editorVersion
            );
        });

        $orderedIds = collect([$current->id, $requested->id])->sort()->values()->all();
        $lockQueryIndex = collect($queries)->search(fn (array $query): bool => str_contains($query['sql'], 'from "courses"')
                && str_contains($query['sql'], 'order by "id" asc')
                && str_contains($query['sql'], 'in ('.implode(', ', $orderedIds).')')
        );
        $syncDeleteIndex = collect($queries)->search(fn (array $query): bool => str_starts_with($query['sql'], 'delete from "classification_course"')
        );
        $classificationLockIndex = collect($queries)->search(fn (array $query): bool => str_contains($query['sql'], 'from "classifications"')
                && str_contains($query['sql'], '"classifications"."id" = ?')
        );

        self::assertNotFalse($lockQueryIndex, 'Affected course IDs were not selected in stable order.');
        self::assertNotFalse($classificationLockIndex, 'The classification was not reloaded after course locks.');
        self::assertNotFalse($syncDeleteIndex, 'The membership replacement did not run.');
        self::assertLessThan($classificationLockIndex, $lockQueryIndex);
        self::assertLessThan($syncDeleteIndex, $classificationLockIndex);
        $courseLock = array_search('courses:update', $locks, true);
        $classificationLock = array_search('classifications:update', $locks, true);
        self::assertNotFalse($courseLock, 'Affected courses were not locked for update.');
        self::assertNotFalse($classificationLock, 'The classification was not locked for update.');
        self::assertLessThan($classificationLock, $courseLock);
        self::assertSame([$requested->id], $row->courses()->pluck('courses.id')->all());
    }

    public function test_row_save_preserves_hidden_draft_membership_and_counts_only_canonical_courses(): void
    {
        $canonical = $this->publishedCourse('كورس له مسودة', 10);
        $row = Classification::query()->create([
            'name_ar' => 'صف محفوظ',
            'name_en' => 'Preserved row',
            'show_on_home' => true,
            'home_order' => 10,
        ]);
        $row->courses()->attach($canonical->id);
        $draft = app(CourseStagedAuthoringService::class)->draftFor($canonical);
        self::assertTrue(CourseAuthoringRevision::query()
            ->where('canonical_course_id', $canonical->id)
            ->where('revision_course_id', $draft->id)
            ->exists());
        self::assertTrue(DB::table('classification_course')
            ->where('classification_id', $row->id)
            ->where('course_id', $draft->id)
            ->exists());

        $edit = $this->rowEditor($row);
        self::assertSame(
            [$canonical->id],
            array_map('intval', $edit->get('data.course_ids'))
        );
        $edit->fillForm(['course_ids' => [$canonical->id]])->call('save')->assertHasNoFormErrors();

        self::assertTrue(DB::table('classification_course')
            ->where('classification_id', $row->id)
            ->where('course_id', $draft->id)
            ->exists());
        self::assertSame(
            1,
            (int) $this->rowList()
                ->instance()->getTableRecords()
                ->firstWhere('id', $row->id)
                ->home_courses_count
        );
    }

    public function test_row_save_preserves_hidden_canonical_membership_that_the_editor_cannot_select(): void
    {
        $visible = $this->publishedCourse('ظاهر في الاختيارات', 10);
        $hidden = $this->course('منشور مخفي مؤقتًا', false, false, 20);
        $row = Classification::query()->create([
            'name_ar' => 'صف يحتفظ بالتصنيف',
            'name_en' => 'Preserved taxonomy',
            'show_on_home' => true,
            'home_order' => 10,
        ]);
        $row->courses()->sync([$visible->id, $hidden->id]);

        $edit = $this->rowEditor($row);
        $this->assertChoices($edit, $visible, $hidden);
        self::assertSame([$visible->id], array_map('intval', $edit->get('data.course_ids')));

        $edit->fillForm(['name_ar' => 'صف يحتفظ بالتصنيف بعد التعديل', 'course_ids' => [$visible->id]])->call('save')->assertHasNoFormErrors();

        self::assertEqualsCanonicalizing(
            [$visible->id, $hidden->id],
            $row->courses()->pluck('courses.id')->all()
        );
        self::assertSame(
            1,
            (int) $this->rowList()
                ->instance()->getTableRecords()
                ->firstWhere('id', $row->id)
                ->home_courses_count
        );
    }

    public function test_empty_row_can_be_deleted_when_only_a_course_revision_still_references_it(): void
    {
        $course = $this->publishedCourse('كورس له نسخة تحرير', 10);
        $row = Classification::query()->create([
            'name_ar' => 'صف انتهى استخدامه',
            'name_en' => 'Retired row',
            'show_on_home' => true,
            'home_order' => 10,
        ]);
        $row->courses()->attach($course->id);
        $draft = app(CourseStagedAuthoringService::class)->draftFor($course);
        $edit = $this->rowEditor($row);

        $edit->fillForm(['course_ids' => []])->call('save')->assertHasNoFormErrors();
        $index = $this->rowList();
        self::assertSame(0, (int) $index->instance()->getTableRecords()
            ->firstWhere('id', $row->id)->home_courses_count);
        self::assertTrue($draft->classifications()->whereKey($row->id)->exists());

        $queries = [];
        DB::listen(static function ($query) use (&$queries): void {
            $queries[] = strtolower($query->sql);
        });
        self::assertTrue(app(AdminClassificationAuthoringService::class)->delete($row));

        $this->assertDatabaseMissing('classifications', ['id' => $row->id]);
        $this->assertDatabaseMissing('classification_course', ['classification_id' => $row->id]);
        $this->assertDatabaseHas('courses', ['id' => $course->id]);
        $this->assertDatabaseHas('courses', ['id' => $draft->id]);
        $courseLock = collect($queries)->search(fn (string $sql): bool => str_contains($sql, 'from "courses"') && str_contains($sql, 'order by "id" asc')
                && str_contains($sql, 'in ('.$course->id.', '.$draft->id.')')
        );
        $rowLock = collect($queries)->search(fn (string $sql): bool => str_contains($sql, 'from "classifications"')
                && str_contains($sql, '"classifications"."id" = ?')
        );
        self::assertNotFalse($courseLock, 'Canonical owner and revision must be selected before the row.');
        self::assertNotFalse($rowLock);
        self::assertLessThan($rowLock, $courseLock);
    }

    public function test_delete_retries_when_a_new_revision_membership_arrives_after_its_course_snapshot(): void
    {
        $first = $this->publishedCourse('كورس أول', 10);
        $second = $this->publishedCourse('كورس ثان', 20);
        $firstDraft = app(CourseStagedAuthoringService::class)->draftFor($first);
        $secondDraft = app(CourseStagedAuthoringService::class)->draftFor($second);
        $row = Classification::query()->create([
            'name_ar' => 'صف يتغير أثناء الحذف',
            'name_en' => 'Changing row',
            'show_on_home' => true,
            'home_order' => 10,
        ]);
        $row->courses()->attach($firstDraft->id);
        $changed = false;
        // Controlled interleaving, not a claim of concurrent SQLite row locks.
        DB::listen(static function ($query) use (&$changed, $row, $secondDraft): void {
            $sql = strtolower($query->sql);
            if (! $changed && str_contains($sql, 'from "courses"')
                && str_contains($sql, 'order by "id" asc')) {
                $changed = true;
                $row->courses()->attach($secondDraft->id);
            }
        });

        try {
            app(AdminClassificationAuthoringService::class)->delete($row);
            self::fail('A changed membership must stop deletion.');
        } catch (ValidationException $error) {
            self::assertArrayHasKey('classification', $error->errors());
        }
        self::assertTrue($changed);
        $this->assertDatabaseHas('classifications', ['id' => $row->id]);

        $row->courses()->syncWithoutDetaching([$secondDraft->id]);
        $this->rowList()->callTableAction('remove', $row)->assertNotified('تم الحذف');
        $this->assertDatabaseMissing('classifications', ['id' => $row->id]);
    }

    public function test_row_with_a_hidden_canonical_course_is_not_deleted(): void
    {
        $course = $this->course('كورس مخفي', false, false, 10);
        $row = Classification::query()->create([
            'name_ar' => 'تصنيف الكورس',
            'name_en' => 'Course taxonomy',
            'show_on_home' => false,
            'home_order' => 10,
        ]);
        $row->courses()->attach($course->id);

        $this->rowList()->callTableAction('remove', $row)->assertNotified('بقيت صفوف مرتبطة بكورسات');

        $this->assertDatabaseHas('classifications', ['id' => $row->id]);
        $this->assertDatabaseHas('classification_course', [
            'classification_id' => $row->id,
            'course_id' => $course->id,
        ]);
    }

    private function publishedCourse(string $name, int $order): Course
    {
        $course = $this->course($name, false, true, $order);
        $module = CourseModule::query()->create([
            'course_id' => $course->id,
            'title_ar' => 'الوحدة الأولى',
            'order' => 1,
        ]);
        $lesson = Lesson::query()->create([
            'list_id' => $course->id,
            'title_ar' => 'المقطع الأول',
            'description_ar' => 'محتوى المقطع',
            'video_source_type' => 'youtube',
            'video_link' => 'https://www.youtube.com/watch?v=home-curation',
            'is_opened' => true,
        ]);
        CourseSection::query()->create([
            'course_id' => $course->id,
            'module_id' => $module->id,
            'title_ar' => 'المقطع الأول',
            'section_type' => 'lesson',
            'sectionable_type' => Lesson::class,
            'sectionable_id' => $lesson->id,
            'order' => 1,
        ]);
        CourseAccessPlan::query()->create([
            'course_id' => $course->id,
            'code' => 'basic',
            'name_ar' => 'التعلّم',
            'price_coins' => 100,
            'certificate_enabled' => true,
            'is_active' => true,
            'sort_order' => 10,
        ]);

        return $course;
    }

    private function rowEditor(Classification $row): Testable
    {
        return Livewire::test(EditClassification::class, ['record' => $row->id]);
    }

    private function rowList(): Testable
    {
        return Livewire::test(ListClassifications::class);
    }

    private function assertChoices(Testable $editor, Course $visible, Course $hidden): void
    {
        $editor->assertFormFieldExists('course_ids', fn (Select $field): bool => isset($field->getOptions()[$visible->id]) && ! isset($field->getOptions()[$hidden->id]));
    }

    private function course(string $name, bool $comingSoon, bool $visible, int $order): Course
    {
        $course = new Course;
        $course->forceFill([
            'tenant_id' => 1,
            'name_ar' => $name,
            'description_ar' => 'وصف واضح للكورس',
            'image' => 'courses/home-curation.jpg',
            'price' => 100,
            'is_coming_soon' => $comingSoon,
            'is_catalog_visible' => $visible,
            'home_sort_order' => $order,
            'authoring_version' => 1,
        ])->save();

        return $course;
    }
}
