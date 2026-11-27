<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Pages\ProductAnalytics;
use App\Http\Middleware\RequireAdminMfa;
use App\Models\Course;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

final class FilamentProductAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(RequireAdminMfa::class);
        $this->actingAs(User::query()->forceCreate(['role' => 'admin', 'active' => true]), 'web');
        Filament::setCurrentPanel(Filament::getPanel('operations'));
    }

    public function test_native_analytics_renders_existing_sections_and_changes_period_without_writes(): void
    {
        $page = Livewire::test(ProductAnalytics::class)->assertOk()->assertSee('مسار شراء الكورس المرصود')
            ->assertSee('لا توجد بدايات متابعة مرصودة في هذه الفترة');
        $page->fillForm(['period' => 'all'])->call('applyReportFilters')->assertHasNoFormErrors();
        self::assertSame('all', $page->instance()->report()['period']->key);
        self::assertSame('unavailable', $page->instance()->report()['analytics']['changes']['events']['status']);
        $page->fillForm(['period' => '365d'])->call('applyReportFilters')->assertHasFormErrors(['period']);
        self::assertSame('all', $page->instance()->report()['period']->key);
    }

    public function test_selected_course_never_displays_platform_topups_as_course_revenue(): void
    {
        $course = Course::query()->forceCreate(['tenant_id' => 1, 'name_ar' => 'كورس محدد', 'is_coming_soon' => true]);
        $page = Livewire::test(ProductAnalytics::class)->fillForm(['period' => '7d', 'course_id' => $course->id])
            ->call('applyReportFilters')->assertHasNoFormErrors()->assertSee('تحصيل باقات العملات على مستوى المنصة لا يُنسب إلى كورس بعينه');
        self::assertNull($page->instance()->report()['paymentChannelReport']);
        self::assertNull($page->instance()->report()['invoiceReport']);
    }

    public function test_course_search_can_find_and_select_archived_courses_outside_the_first_fifty_options(): void
    {
        foreach (range(1, 50) as $number) {
            Course::query()->forceCreate([
                'tenant_id' => 1,
                'name_ar' => sprintf('تجربة %03d', $number),
                'is_coming_soon' => true,
            ]);
        }
        $archived = Course::query()->forceCreate([
            'tenant_id' => 1,
            'name_ar' => 'نهائي 100%',
            'name_en' => 'Analytics target 100%',
            'is_coming_soon' => true,
        ]);
        $archived->delete();
        Course::query()->forceCreate([
            'tenant_id' => 1,
            'name_ar' => 'نهائي 1000',
            'name_en' => 'Analytics target 1000',
            'is_coming_soon' => true,
        ]);

        $page = Livewire::test(ProductAnalytics::class)->assertOk();
        $field = $page->instance()->form->getFlatFields()['course_id'];
        $initial = $field->getOptionsForJs();
        self::assertCount(50, $initial);
        self::assertNotContains((string) $archived->id, array_column($initial, 'value'));

        $page->call('callSchemaComponentMethod', $field->getKey(), 'getSearchResultsForJs', ['Analytics target 100%'])
            ->assertReturned([['label' => 'نهائي 100%', 'value' => (string) $archived->id, 'isDisabled' => false]]);

        $page->fillForm(['course_id' => $archived->id])
            ->call('applyReportFilters')->assertHasNoFormErrors();
        self::assertSame($archived->id, $page->instance()->report()['filters']['course_id']);
        self::assertSame('نهائي 100%', $page->instance()->form->getFlatFields()['course_id']->getOptionLabel());
    }

    public function test_content_operator_cannot_open_product_analytics(): void
    {
        $this->actingAs(User::query()->forceCreate(['role' => 'moderator', 'active' => true]), 'web');
        $this->get(ProductAnalytics::getUrl())->assertForbidden();
    }
}
