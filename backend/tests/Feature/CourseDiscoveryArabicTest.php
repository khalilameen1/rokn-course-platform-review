<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Middleware\AppFrontNameSpace;
use App\Http\Middleware\RequireAdminMfa;
use App\Models\Classification;
use App\Models\Course;
use App\Models\CourseAccessPlan;
use App\Models\CourseModule;
use App\Models\Lesson;
use App\Models\Level;
use App\Models\Path;
use App\Models\User;
use App\Services\AdminLevelAuthoringService;
use App\Services\AdminPathAuthoringService;
use App\Models\CatalogueSearchDocument;
use App\Services\CatalogueSearchIndex;
use App\Services\CourseCatalogueQueryService;
use Meilisearch\Client;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class CourseDiscoveryArabicTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([AppFrontNameSpace::class]);
    }

    public function test_local_search_index_serves_substrings_and_recovers_after_index_loss(): void
    {
        $port = getenv('ROKN_TEST_MEILI_PORT');
        if (! $port) {
            $this->markTestSkipped('Requires local Meilisearch with the CONTAINS filter enabled');
        }
        $host = 'http://127.0.0.1:'.(int) $port;
        config([
            'scout.driver' => 'meilisearch',
            'scout.prefix' => 'test_'.bin2hex(random_bytes(8)).'_',
            'scout.meilisearch.host' => $host,
            'scout.meilisearch.key' => null,
        ]);
        [$course] = $this->publishedCourse('تسعير المنتجات');
        [$draft] = $this->publishedCourse('تصوير المنتجات');
        $draft->update(['is_catalog_visible' => false]);
        $client = app(Client::class);
        $catalogue = app(CourseCatalogueQueryService::class);
        $index = app(CatalogueSearchIndex::class);
        $uid = (new CatalogueSearchDocument)->searchableAs();

        try {
            $index->sync($catalogue, $client);
            foreach (['منتج', 'احمد', 'اداره'] as $word) {
                self::assertSame([(int) $course->id], $index->matches($word, [$word], $catalogue->revision()));
                $this->getJson('/api/v1/search/courses?'.http_build_query(['q' => $word]))
                    ->assertOk()->assertJsonCount(1, 'data.items')
                    ->assertJsonPath('data.items.0.course_id', $course->id);
            }
            $client->waitForTask($client->deleteIndex($uid)['taskUid']);
            self::assertNull($index->matches('منتج', ['منتج'], $catalogue->revision()));
            $index->sync($catalogue, $client);
            self::assertSame([(int) $course->id], $index->matches('منتج', ['منتج'], $catalogue->revision()));
        } finally {
            $client->waitForTask($client->deleteIndex($uid)['taskUid']);
        }
    }

    public function test_category_chip_and_arabic_spellings_find_the_same_public_course(): void
    {
        [$course] = $this->publishedCourse('تسعير المنتجات');
        $category = $course->classifications()->firstOrFail();
        $category->update(['name_ar' => 'إدارة الأعمال']);

        $url = '/api/v1/search/courses?';
        $this->getJson($url.http_build_query(['classification_id' => $category->id]))
            ->assertOk()->assertJsonPath('data.items.0.course_id', $course->id);
        $this->getJson($url.http_build_query(['classification_id' => $category->id + 1]))
            ->assertOk()->assertJsonCount(0, 'data.items');
        foreach (['اداره الاعمال', 'إدارة الأعمال', 'اداره الاعمال'] as $spelling) {
            $this->getJson($url.http_build_query(['q' => $spelling]))
                ->assertOk()->assertJsonPath('data.items.0.course_id', $course->id);
        }
        $this->getJson('/api/v1/search/courses')->assertUnprocessable();
    }

    public function test_arabic_variants_find_the_same_published_course(): void
    {
        [$course] = $this->publishedCourse('إدارة الأعمال ٣');

        $this->getJson('/api/v1/search/courses?q=اداره%20الاعمال%203')
            ->assertOk()
            ->assertJsonPath('data.items.0.course_id', $course->id);
    }

    public function test_search_filters_keep_the_public_catalogue_query_executable(): void
    {
        [$course] = $this->publishedCourse('تصميم الشعارات');
        $classificationId = (int) $course->classifications()->value('classifications.id');

        $this->getJson('/api/v1/search/courses?'.http_build_query([
            'q' => 'تصميم',
            'classification_id' => $classificationId,
        ]))
            ->assertOk()
            ->assertJsonPath('data.items.0.course_id', $course->id);
    }

    public function test_retired_course_leaves_discovery_and_details(): void
    {
        [$course] = $this->publishedCourse('صناعة المحتوى');

        $this->getJson('/api/v1/search/courses?q=المحتوي')
            ->assertOk()
            ->assertJsonPath('data.items.0.course_id', $course->id);

        $course->delete();

        $this->getJson('/api/v1/search/courses?q=المحتوي')
            ->assertOk()
            ->assertJsonCount(0, 'data.items');
        $this->getJson("/api/v1/courses/{$course->id}/details")
            ->assertNotFound();
    }

    public function test_administrator_restores_archive_as_hidden_draft_without_losing_cover(): void
    {
        [$course] = $this->publishedCourse('كورس قابل للاستعادة');
        $photo = $course->allPhotos()->create([
            'path' => 'courses/restorable-cover.jpg',
            'type' => 'featured',
        ]);
        $course->delete();

        $this->assertDatabaseHas('photos', ['id' => $photo->id]);

        $admin = new User;
        $admin->forceFill([
            'name' => 'Rokn Admin',
            'email' => 'admin-'.str()->uuid().'@example.test',
            'role' => 'admin',
            'active' => true,
        ])->save();
        $this->withoutMiddleware();
        $this->actingAs($admin)
            ->post("/dashboard/courses/{$course->id}/restore")
            ->assertRedirect(route('admin.courses.show', $course->id));

        $restored = Course::query()->findOrFail($course->id);
        self::assertFalse((bool) $restored->is_catalog_visible);
        self::assertTrue((bool) $restored->is_coming_soon);
        self::assertFalse((bool) $restored->is_main_course);
        $this->assertDatabaseHas('photos', ['id' => $photo->id]);
    }

    public static function restoredCourseAssociations(): array
    {
        return [
            'badge level' => [Level::class, AdminLevelAuthoringService::class, 'level_id', ['name_ar' => 'Junior', 'name_en' => 'Junior', 'order' => 1]],
            'learning path' => [Path::class, AdminPathAuthoringService::class, 'path_id', ['title_ar' => 'Design', 'title_en' => 'Design']],
        ];
    }

    #[DataProvider('restoredCourseAssociations')]
    public function test_an_archived_draft_keeps_its_relationship_on_restore(
        string $modelClass,
        string $authoringService,
        string $foreignKey,
        array $attributes
    ): void {
        $association = $modelClass::query()->create($attributes);
        $course = Course::query()->forceCreate([
            ...(Schema::hasColumn('courses', 'tenant_id') ? ['tenant_id' => 1] : []),
            'name_ar' => 'Restorable draft',
            'name_en' => 'Restorable draft',
            'course_type' => 'online',
            'price' => 100,
            'is_coming_soon' => true,
            'is_catalog_visible' => false,
            'authoring_version' => 1,
            $foreignKey => $association->id,
        ]);
        $admin = User::query()->forceCreate([
            'name' => 'Rokn Admin',
            'email' => 'archive-admin@example.test',
            'role' => 'admin',
            'active' => true,
        ]);

        $this->withoutMiddleware(RequireAdminMfa::class);
        $this->actingAs($admin, 'web')
            ->delete(route('admin.courses.destroy', $course), ['authoring_version' => 1])
            ->assertRedirect(route('admin.courses.index'));
        $this->assertSoftDeleted($course);

        $removed = app($authoringService)->deleteIfUnused((int) $association->id);
        $this->post(route('admin.courses.restore', $course->id))
            ->assertRedirect(route('admin.courses.show', $course->id));

        $restored = Course::query()->findOrFail($course->id);
        self::assertSame((int) $association->id, (int) $restored->getAttribute($foreignKey));
        self::assertFalse($removed);
        self::assertNotNull($association->fresh());
    }

    /** @return array{Course, Lesson} */
    private function publishedCourse(string $title): array
    {
        $teacher = new User;
        $teacher->forceFill([
            'name' => 'أحمد أمين',
            'email' => 'teacher-'.str()->uuid().'@example.test',
            'role' => 'teacher',
            'active' => true,
        ])->save();

        $course = new Course;
        $course->forceFill([
            'tenant_id' => 1,
            'name_ar' => $title,
            'name_en' => 'Business Course',
            'description_ar' => 'كورس عربي عملي',
            'description_en' => 'Practical course',
            'teacher_id' => $teacher->id,
            'image' => '/images/course-cover.jpg',
            'is_catalog_visible' => true,
            'is_coming_soon' => false,
            'home_sort_order' => 10,
        ])->save();

        $classification = Classification::query()->create([
            'name_ar' => 'إدارة',
            'name_en' => 'Business',
            'show_on_home' => true,
            'home_order' => 10,
        ]);
        $course->classifications()->attach($classification->id);
        CourseAccessPlan::query()->create([
            'course_id' => $course->id,
            'code' => CourseAccessPlan::BASIC,
            'name_ar' => 'الأساسية',
            'price_coins' => 100,
            'is_active' => true,
        ]);

        $lesson = Lesson::query()->create([
            'list_id' => $course->id,
            'title' => 'المقطع الأول',
            'title_ar' => 'المقطع الأول',
            'duration_minutes' => 5,
            'is_opened' => true,
        ]);
        $module = CourseModule::query()->create([
            'course_id' => $course->id,
            'title_ar' => 'محتوى الكورس',
            'order' => 1,
        ]);
        DB::table('course_sections')->insert([
            'course_id' => $course->id,
            'module_id' => $module->id,
            'title' => 'المقطع الأول',
            'title_ar' => 'المقطع الأول',
            'section_type' => 'lesson',
            'sectionable_type' => Lesson::class,
            'sectionable_id' => $lesson->id,
            'order' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [$course, $lesson];
    }
}
