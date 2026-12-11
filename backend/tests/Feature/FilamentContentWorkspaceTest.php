<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Pages\ContentWorkspace;
use App\Filament\Pages\Dashboard;
use App\Filament\Widgets\TodayStats;
use App\Http\Middleware\RequireAdminMfa;
use App\Models\Classification;
use App\Models\Course;
use App\Models\User;
use App\Services\AdminHomeReadService;
use App\Services\CourseStagedAuthoringService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

final class FilamentContentWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->withoutMiddleware(RequireAdminMfa::class);
        Filament::setCurrentPanel(Filament::getPanel('operations'));
    }

    public function test_native_pagination_uses_the_owner_and_projects_only_display_fields(): void
    {
        $this->actingAs(User::query()->forceCreate(['role' => 'moderator', 'active' => true]), 'web');
        for ($index = 1; $index <= 13; $index++) {
            Course::query()->forceCreate(['tenant_id' => 1, 'name_ar' => 'كورس '.$index, 'is_coming_soon' => true,
                'updated_at' => now()->subMinutes($index)]);
        }
        $page = Livewire::test(ContentWorkspace::class)->assertOk();
        $rows = $page->instance()->getTableRecords();
        self::assertSame(13, $rows->total());
        self::assertCount(12, $rows);
        self::assertSame('كورس 1', $rows->first()['title']);
        self::assertSame(['title', 'status', 'missing', 'modules', 'sections', 'updated', 'url', '__key'], array_keys($rows->first()));
        $page->call('gotoPage', 2);
        $rows = $page->instance()->getTableRecords();
        self::assertSame(2, $rows->currentPage());
        self::assertCount(1, $rows);
        self::assertSame('كورس 13', $rows->first()['title']);
        self::assertSame(13, $page->instance()->report()['contentSummary']['courses']);
        Http::assertNothingSent();
    }

    public function test_default_home_does_not_resolve_the_heavy_financial_report(): void
    {
        $this->app->bind(AdminHomeReadService::class, static function (): never {
            throw new \LogicException('Daily dashboard must not resolve the full financial report');
        });
        $this->actingAs(User::query()->forceCreate(['role' => 'admin', 'active' => true]), 'web');
        $this->get(route('admin.dashboard'))->assertRedirect(Dashboard::getUrl());
        $this->get(Dashboard::getUrl())->assertOk();
        Livewire::test(TodayStats::class)->assertOk()->assertSee('مبيعات اليوم المؤكدة');
        Livewire::test(Dashboard::class)->assertActionHasUrl('content', ContentWorkspace::getUrl());
    }

    public function test_a_learner_cannot_open_the_content_workspace(): void
    {
        $this->actingAs(User::query()->forceCreate(['role' => 'client', 'active' => true]), 'web');
        $this->get(ContentWorkspace::getUrl())->assertForbidden();
    }

    public function test_basic_card_audit_uses_teacher_activity_and_live_status_survives_a_working_draft(): void
    {
        $this->actingAs(User::query()->forceCreate(['role' => 'moderator', 'active' => true]), 'web');
        $active = User::query()->forceCreate(['name_ar' => 'محاضر نشط', 'role' => 'teacher', 'active' => true]);
        $inactive = User::query()->forceCreate(['name_ar' => 'محاضر غير نشط', 'role' => 'teacher', 'active' => false]);
        $category = Classification::query()->create(['name_ar' => 'تصنيف', 'name_en' => 'Category']);
        $attributes = ['tenant_id' => 1, 'description_ar' => 'وصف البطاقة', 'image' => 'courses/cover.webp'];
        $ready = Course::query()->forceCreate($attributes + ['name_ar' => 'مسودة بياناتها كاملة', 'is_coming_soon' => true]);
        $incomplete = Course::query()->forceCreate($attributes + ['name_ar' => 'مسودة بمحاضر غير نشط', 'is_coming_soon' => true]);
        $live = Course::query()->forceCreate($attributes + ['name_ar' => 'النسخة المنشورة', 'is_coming_soon' => false, 'is_catalog_visible' => true]);
        foreach ([[$ready, $active], [$incomplete, $inactive], [$live, $active]] as [$course, $teacher]) {
            $course->teachers()->attach($teacher->id);
            $course->classifications()->attach($category->id);
        }
        $draft = app(CourseStagedAuthoringService::class)->draftFor($live);
        $draft->update(['name_ar' => 'عنوان لسه ما اتنشرش']);

        $page = Livewire::test(ContentWorkspace::class)->assertOk()
            ->assertSee('البيانات مكتملة')
            ->assertSee('نسخة منشورة · تعديلات محفوظة كمسودة');
        $rows = $page->instance()->getTableRecords()->getCollection()->keyBy('title');
        self::assertSame('مسودة بمحاضر غير نشط', $rows->first()['title']);
        self::assertSame('1 عناصر مطلوبة في البيانات الأساسية', $rows->first()['missing']);
        self::assertNull($rows[$ready->name_ar]['missing']);
        self::assertNull($rows[$draft->name_ar]['missing']);
        self::assertSame(route('admin.courses.show', $draft), $rows[$draft->name_ar]['url']);
    }
}
