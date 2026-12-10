<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Pages\CommercialReport;
use App\Http\Middleware\RequireAdminMfa;
use App\Models\AiUsageEvent;
use App\Models\Course;
use App\Models\CourseEnrollment;
use App\Models\Order;
use App\Models\StaffMember;
use App\Models\User;
use App\Services\CourseCommercialReportService;
use App\Services\PlatformCommercialReportService;
use App\Support\ReportPeriod;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Infolists\Components\TextEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class FilamentCommercialReportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->withoutMiddleware(RequireAdminMfa::class);
        $this->actingAs(User::query()->forceCreate(['role' => 'admin', 'active' => true]), 'web');
        Filament::setCurrentPanel(Filament::getPanel('operations'));
    }

    public function test_native_report_validates_period_and_keeps_current_cohort_invoices_unassigned(): void
    {
        $page = Livewire::test(CommercialReport::class)->assertOk()->assertSee('اقتصاديات التشغيل')->assertSee('الخدمات المدفوعة');
        $page->fillForm(['period' => '7d', 'q' => 'طالب'])->call('applyReportFilters')->assertHasNoFormErrors();
        self::assertSame('7d', $page->instance()->report()['period']->key);
        self::assertNull($page->instance()->report()['provider_invoice_report']);
        $page->assertSee('لا تُنسب فواتير المنصة إلى هذا التجمع');
        $page->fillForm(['period' => 'future'])->call('applyReportFilters')->assertHasFormErrors(['period']);
        self::assertSame('7d', $page->instance()->report()['period']->key);
    }

    public function test_provider_unknown_is_not_zero_and_student_details_preserve_actual_zero_metrics(): void
    {
        $student = User::query()->forceCreate(['name_ar' => 'طالب التكلفة', 'email' => 'cost-student@example.test', 'role' => 'client', 'active' => true]);
        $course = Course::query()->forceCreate(['tenant_id' => 1, 'name_ar' => 'كورس التكلفة', 'is_coming_soon' => true]);
        $enrollment = CourseEnrollment::query()->forceCreate(['tenant_id' => 1, 'user_id' => $student->id, 'course_id' => $course->id, 'is_active' => true, 'enrolled_at' => now()]);
        $usage = AiUsageEvent::query()->create(['request_id' => (string) Str::uuid(), 'enrollment_id' => $enrollment->id, 'user_id' => $student->id,
            'course_id' => $course->id, 'feature' => 'course_chat', 'status' => 'completed', 'total_tokens' => 100, 'cost_usd' => .025,
            'metadata' => ['cost_usage_source' => 'reservation_fallback'], 'completed_at' => now()]);
        $page = Livewire::test(CommercialReport::class)->assertOk()->assertSee('بانتظار التأكيد')->assertDontSee('$0.025000');
        $page->mountAction(TestAction::make('details')->table($student->id))->assertSee('طالب التكلفة')->assertSee('إشعارات مقروءة')->assertSee('0')->unmountAction();
        $usage->update(['cost_usd' => 0, 'metadata' => ['cost_usage_source' => 'provider']]);
        $confirmed = Livewire::test(CommercialReport::class)->assertSee('$0.000000');
        self::assertTrue($confirmed->instance()->report()['ai_cost_complete']);
        self::assertNull($confirmed->instance()->report()['service_cost_egp']);
        $courseEntry = $confirmed->instance()->getSchema('infolist')->getComponentByStatePath('courses.0.name', withHidden: true);
        self::assertInstanceOf(TextEntry::class, $courseEntry);
        self::assertSame(route('admin.courses.show', ['course' => $course->id, 'tab' => 'commercial-report', 'period' => 'all']).'#commercial-report', $courseEntry->getUrl());
    }

    public function test_second_student_page_fetches_only_visible_identities_and_exports_all_results(): void
    {
        $course = Course::query()->forceCreate(['tenant_id' => 1, 'name_ar' => 'كورس التقرير', 'is_coming_soon' => true]);
        $ids = [];
        for ($i = 1; $i <= 31; $i++) {
            $user = User::query()->forceCreate(['role' => 'client', 'active' => true, 'name_ar' => 'طالب '.$i]);
            $ids[] = $user->id;
            CourseEnrollment::query()->forceCreate(['tenant_id' => 1, 'user_id' => $user->id, 'course_id' => $course->id,
                'is_active' => true, 'enrolled_at' => now()]);
        }
        $read = [];
        User::retrieved(static function (User $user) use (&$read): void {
            if ($user->role === 'client') {
                $read[$user->id] = true;
            }
        });
        $service = app(PlatformCommercialReportService::class);
        $overview = $service->overview();
        $page = $service->studentPage($overview, 2, 30);
        self::assertSame(31, $overview['unique_students']);
        self::assertSame(31, $page->total());
        self::assertSame([$ids[30]], array_keys($read));
        self::assertSame([$ids[30]], $page->getCollection()->keys()->all());
        $read = [];
        $filtered = $service->overview(['q' => 'طالب 31']);
        self::assertSame(1, $filtered['unique_students']);
        self::assertSame([$ids[30]], $service->studentPage($filtered, 1, 30)->getCollection()->keys()->all());
        self::assertSame([$ids[30]], array_keys($read));
        self::assertCount(31, $service->report()['student_rows']);
        $individual = app(CourseCommercialReportService::class)->forCoursePage($course, ReportPeriod::fromKey('all'), 2, 25);
        self::assertSame(31, $individual['historical_students']);
        self::assertCount(6, $individual['student_rows']);
    }

    public function test_platform_export_streams_complete_students_across_batches_and_respects_course_search(): void
    {
        $first = Course::query()->forceCreate(['tenant_id' => 1, 'name_ar' => 'Course A']);
        $second = Course::query()->forceCreate(['tenant_id' => 1, 'name_ar' => 'Course B']);
        $enroll = static fn (User $student, Course $course) => CourseEnrollment::query()->forceCreate([
            'tenant_id' => 1, 'user_id' => $student->id, 'course_id' => $course->id, 'is_active' => true, 'enrolled_at' => now(),
        ]);
        $ids = [];
        for ($i = 0; $i < 251; $i++) {
            $student = User::query()->forceCreate(['role' => 'client', 'active' => true, 'name_ar' => 'Student '.$i]);
            $ids[] = $student->id;
            $enroll($student, $first);
            if ($i === 0 || $i === 250) {
                $enroll($student, $second);
            }
        }
        $read = [];
        User::retrieved(static function (User $student) use (&$read): void {
            $read[$student->id] = true;
        });
        $report = app(PlatformCommercialReportService::class);
        $period = ReportPeriod::fromKey('all');
        $exported = [];
        $report->eachExportStudent([], $period, function (array $row) use (&$exported, &$read, $ids): void {
            if ($exported === []) {
                self::assertArrayNotHasKey($ids[250], $read);
            }
            $exported[] = $row['user_id'];
            if (in_array($row['user_id'], [$ids[0], $ids[250]], true)) {
                self::assertSame(['Course A', 'Course B'], $row['courses']->all());
            }
        });
        self::assertSame($ids, $exported);
        $filtered = [];
        $report->eachExportStudent(['q' => 'Course B'], $period, function (array $row) use (&$filtered): void {
            $filtered[] = $row['user_id'];
            self::assertSame(['Course B'], $row['courses']->values()->all());
        });
        self::assertSame([$ids[0], $ids[250]], $filtered);
    }

    public function test_commercial_cohort_search_finds_other_language_names_and_titles_in_table_and_csv(): void
    {
        app()->setLocale('ar');
        $student = User::query()->forceCreate(['name_ar' => 'طالب التقرير', 'name_en' => 'Learner 20%_off',
            'email' => 'bilingual@example.test', 'role' => 'client', 'active' => true]);
        $other = User::query()->forceCreate(['name_ar' => 'طالب آخر', 'name_en' => 'Learner 20Xoff',
            'email' => 'unmatched@example.test', 'role' => 'client', 'active' => true]);
        $course = Course::query()->forceCreate(['tenant_id' => 1, 'name_ar' => 'كورس التصميم', 'name_en' => 'Design 30%_live']);
        $unrelated = Course::query()->forceCreate(['tenant_id' => 1, 'name_ar' => 'كورس آخر', 'name_en' => 'Design 30Xlive']);
        foreach ([[$student, $course], [$other, $unrelated]] as [$learner, $enrolledCourse]) {
            CourseEnrollment::query()->forceCreate(['tenant_id' => 1, 'user_id' => $learner->id,
                'course_id' => $enrolledCourse->id, 'is_active' => true, 'enrolled_at' => now()]);
        }

        foreach (['20%_off', '30%_live'] as $search) {
            Livewire::withQueryParams(['filters' => ['q' => $search]])->test(CommercialReport::class)
                ->assertSee('طالب التقرير')->assertDontSee('طالب آخر');
            $response = $this->get(route('admin.operating-costs.report.export', ['q' => $search]))->assertOk();
            $csv = $response->streamedContent();
            self::assertStringContainsString('bilingual@example.test', $csv);
            self::assertStringNotContainsString('unmatched@example.test', $csv);
        }
    }

    public function test_content_operator_cannot_open_financial_report(): void
    {
        $this->actingAs(User::query()->forceCreate(['role' => 'moderator', 'active' => true]), 'web');
        $this->get(CommercialReport::getUrl())->assertForbidden();
    }

    public function test_finance_only_drills_down_to_the_permitted_report_with_the_same_period(): void
    {
        $operator = User::query()->forceCreate(['role' => 'moderator', 'active' => true]);
        StaffMember::query()->create(['user_id' => $operator->id])->givePermissionTo(Permission::findOrCreate('finance.read', 'web'));
        $this->actingAs($operator, 'web');
        $student = User::query()->forceCreate(['role' => 'client', 'active' => true]);
        $course = Course::query()->forceCreate(['tenant_id' => 1, 'name_ar' => 'كورس التقرير']);
        CourseEnrollment::query()->forceCreate(['tenant_id' => 1, 'user_id' => $student->id, 'course_id' => $course->id, 'is_active' => true]);

        $page = Livewire::withQueryParams(['filters' => ['period' => '7d']])->test(CommercialReport::class)->assertOk();
        $entry = $page->instance()->getSchema('infolist')->getComponentByStatePath('courses.0.name', withHidden: true);
        $this->get($entry->getUrl())->assertOk()->assertSee('كورس التقرير');
        self::assertSame(CommercialReport::getUrl(['filters' => ['course_id' => $course->id, 'period' => '7d']]), $entry->getUrl());
    }

    public function test_partial_gross_is_labelled_and_not_compared_but_known_gross_does_not_require_net(): void
    {
        $student = User::query()->forceCreate(['role' => 'client', 'active' => true]);
        $course = Course::query()->forceCreate(['tenant_id' => 1, 'name_ar' => 'كورس التحصيل']);
        CourseEnrollment::query()->forceCreate(['tenant_id' => 1, 'user_id' => $student->id, 'course_id' => $course->id, 'is_active' => true]);
        $cash = ['user_id' => $student->id, 'course_id' => $course->id, 'payment_method' => Order::PAYMENT_METHOD_KASHIER,
            'status' => Order::STATUS_APPROVED, 'financial_status' => Order::FINANCIAL_SETTLED, 'gateway_gross_amount' => 60,
            'amount' => 60, 'final_amount' => 60, 'gateway_settlement_status' => 'captured'];
        Order::query()->create($cash + ['gateway_currency' => 'EGP', 'approved_at' => now()->subDays(10)]);
        Order::query()->create($cash + ['gateway_currency' => 'EGP', 'approved_at' => now()->subDay()]);
        $report = app(PlatformCommercialReportService::class);
        $known = $report->overview(['period' => '7d']);
        self::assertTrue($known['cash_gross_complete']);
        self::assertNull($known['net_egp']);
        self::assertSame(0.0, $known['comparisons']['gross_egp']['percentage']);

        Order::query()->create($cash + ['gateway_currency' => 'USD', 'approved_at' => now()->subDay()]);
        $page = Livewire::withQueryParams(['filters' => ['period' => '7d']])->test(CommercialReport::class)
            ->assertSee('60.00 ج.م · مؤكد جزئيًا')->assertSee('تكلفة OpenRouter المؤكدة USD');
        $partial = $page->instance()->report();
        self::assertFalse($partial['cash_gross_complete']);
        self::assertSame('unavailable', $partial['comparisons']['gross_egp']['status']);
    }
}
