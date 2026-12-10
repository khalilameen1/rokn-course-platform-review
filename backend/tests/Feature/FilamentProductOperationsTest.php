<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Pages\ProductAnalytics;
use App\Filament\Pages\ProductOperations;
use App\Http\Middleware\RequireAdminMfa;
use App\Models\CoinEarningMethod;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\Package;
use App\Models\StaffRole;
use App\Models\StoreNotificationEvent;
use App\Models\StorePurchase;
use App\Models\User;
use App\Services\AdminProductOperationsReadService;
use App\Services\BunnyDeliveryService;
use App\Services\BunnyService;
use App\Services\MediaHealthService;
use App\Services\MediaReconciliationService;
use App\Services\StaffRoleService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Mockery;
use Tests\TestCase;

final class FilamentProductOperationsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(RequireAdminMfa::class);
        $this->actingAs(User::query()->forceCreate(['role' => 'admin', 'active' => true]), 'web');
        Filament::setCurrentPanel(Filament::getPanel('operations'));
    }

    public function test_operations_capability_does_not_include_financial_projections(): void
    {
        $owner = auth('web')->user();
        $operator = User::query()->forceCreate(['role' => 'moderator', 'active' => true]);
        $roles = app(StaffRoleService::class);
        $roles->seedDefaults();
        $role = StaffRole::query()->create(['name' => 'product-operator', 'guard_name' => 'web']);
        $role->givePermissionTo('operations.read');
        $roles->assign($owner, $operator->id, [$role->id]);
        $this->actingAs($operator, 'web');
        StoreNotificationEvent::query()->create([
            'provider' => StorePurchase::PROVIDER_GOOGLE,
            'event_id' => 'review-reference',
            'event_type' => 'REFUND',
            'status' => StoreNotificationEvent::STATUS_REVIEW_REQUIRED,
            'payload_sha256' => hash('sha256', 'fixture'),
            'payload' => ['provider_details' => 'fixture'],
            'received_at' => now(),
        ]);

        $analytics = Livewire::test(ProductAnalytics::class)
            ->fillForm(['period' => 'all'])->call('applyReportFilters')
            ->assertOk()->assertSee('الاستخدام المرصود')->assertDontSee('التحصيل حسب القناة')->assertDontSee('الاستهلاك المؤكد بالدولار');
        $report = $analytics->instance()->report();
        self::assertNull($report['paymentChannelReport']);
        self::assertNull($report['invoiceReport']);
        self::assertNull($report['analytics']['ai']);

        $operations = Livewire::test(ProductOperations::class)->assertOk()
            ->assertSee('مراجعة إشعارات المتاجر')->assertSee('review-reference')->assertSee('أعطال التطبيق الفعلية')
            ->assertDontSee('فصل الإيراد عن المكافآت')->assertDontSee('مراجعة تكلفة الخدمات المدفوعة');
        self::assertNull($operations->instance()->report()['finance']);
        self::assertNull($operations->instance()->report()['paymentChannelReport']);
        self::assertArrayNotHasKey('payload', $operations->instance()->report()['storeNotificationReviews']->sole()->getAttributes());

        $this->actingAs($owner, 'web');
        Livewire::test(ProductAnalytics::class)->assertOk()
            ->assertSee('التحصيل')->assertSee('التكلفة')->assertSee('فواتير التشغيل المسجلة');
        Livewire::test(ProductOperations::class)->assertOk()->assertSee('فصل الإيراد عن المكافآت');
    }

    public function test_native_report_and_legacy_bookmark_preserve_all_operational_sections(): void
    {
        $this->get(route('admin.product-operations.index'))->assertRedirect(ProductOperations::getUrl());
        Livewire::test(ProductOperations::class)->assertOk()->assertSee('جاهزية البنية')->assertSee('أعطال التطبيق الفعلية')
            ->assertSee('مراجعة إشعارات المتاجر')->assertSee('فصل الإيراد عن المكافآت')->assertSee('غرفة تشغيل الفيديو')
            ->assertSee('لا توجد حالات مسجلة');
    }

    public function test_store_package_inventory_is_not_a_course_checkout_readiness_check(): void
    {
        $existingPackages = Package::query()->count();
        Package::query()->create([
            'name_ar' => 'باقة المتجر', 'name_en' => 'Store package',
            'price' => 120, 'coins' => 600,
            'google_product_id' => 'rokn.coins.600', 'google_enabled' => true,
        ]);

        Livewire::test(ProductOperations::class)->assertOk()
            ->assertSee('الباقات')->assertDontSee('باقات قابلة للشراء');
        $report = app(AdminProductOperationsReadService::class)->report();

        self::assertSame($existingPackages + 1, $report['counts']['packages']);
        self::assertArrayNotHasKey('packages', $report['readiness']);
    }

    public function test_reward_readiness_counts_only_tasks_available_to_learners(): void
    {
        config(['whatsapp.enabled' => false]);
        CoinEarningMethod::query()->update(['is_active' => false]);
        $fields = [
            'title_ar' => 'مهمة',
            'title_en' => 'Reward task',
            'coins_amount' => 7,
            'is_active' => true,
            'requires_external_visit' => false,
        ];
        CoinEarningMethod::query()->create([...$fields, 'action_key' => ' welcome_bonus ']);
        CoinEarningMethod::query()->create([...$fields, 'action_key' => '   ']);
        CoinEarningMethod::query()->create([
            ...$fields, 'action_key' => 'broken_destination', 'requires_external_visit' => true,
        ]);

        $report = Livewire::test(ProductOperations::class)->assertOk()->instance()->report();
        self::assertSame(0, $report['counts']['reward_tasks']);
        self::assertFalse($report['readiness']['reward_tasks']);

        CoinEarningMethod::query()->create([...$fields, 'action_key' => 'active_reward']);
        $report = Livewire::test(ProductOperations::class)->assertOk()->instance()->report();
        self::assertSame(1, $report['counts']['reward_tasks']);
        self::assertTrue($report['readiness']['reward_tasks']);
    }

    public function test_recovery_tab_labels_current_checks_including_disaster_recovery_mode(): void
    {
        config(['operations.disaster_recovery_mode' => true]);
        $page = Livewire::test(ProductOperations::class)->assertOk();
        $checks = $page->instance()->report()['backupReadiness']['checks'];
        foreach (array_keys($checks) as $key) {
            $page->assertDontSee($key);
        }
        $page->assertSee('نسخة احتياطية حديثة')->assertSee('تجربة استعادة حديثة')
            ->assertSee('إمكانية فك تشفير علامة النسخ')->assertSee('اتساق البيانات المالية بعد الاستعادة')
            ->assertSee('الملف المستعاد يطابق النسخة الاحتياطية');
    }

    public function test_course_table_is_searchable_paginated_and_excludes_private_configuration(): void
    {
        $course = Course::query()->forceCreate(['tenant_id' => 1, 'name_ar' => 'كورس التقارير', 'is_coming_soon' => true, 'description_ar' => 'PRIVATE-DESCRIPTION-NEVER-TABLE']);
        $other = Course::query()->forceCreate(['tenant_id' => 1, 'name_ar' => 'كورس مختلف', 'is_coming_soon' => true]);
        Livewire::test(ProductOperations::class)->searchTable('كورس التقارير')->assertCanSeeTableRecords([$course->id])
            ->assertCanNotSeeTableRecords([$other->id])->assertDontSee('PRIVATE-DESCRIPTION-NEVER-TABLE');
    }

    public function test_staff_see_the_lowest_active_price_in_pounds_and_unpriced_courses_are_distinct(): void
    {
        $course = Course::query()->forceCreate(['tenant_id' => 1, 'name_ar' => 'كورس مدفوع', 'price' => 0]);
        foreach ([['basic', 25, false], ['guided', 125.75, true], ['mentor', 250, true]] as $index => [$code, $price, $active]) {
            $course->accessPlans()->forceCreate([
                'code' => $code, 'name_ar' => $code, 'price_coins' => 0, 'price_egp' => $price, 'is_active' => $active, 'sort_order' => $index + 1,
            ]);
        }
        $unpriced = Course::query()->forceCreate(['tenant_id' => 1, 'name_ar' => 'كورس بلا سعر', 'price' => 999]);
        Livewire::test(ProductOperations::class)
            ->assertCanSeeTableRecords([$course->id, $unpriced->id])
            ->assertSee(\Illuminate\Support\Number::currency(125.75, 'EGP', 'ar_EG'))
            ->assertSee('غير مسعّر')->assertDontSee('999 عملة');
    }

    public function test_second_page_links_to_the_displayed_course(): void
    {
        $courses = collect(range(1, 11))->map(fn (int $i): Course => Course::query()->forceCreate([
            'tenant_id' => 1, 'name_ar' => 'كورس '.$i, 'is_coming_soon' => true,
        ]));
        $first = $courses->first();
        Livewire::test(ProductOperations::class)
            ->assertCanNotSeeTableRecords([$first->id])
            ->call('setPage', 2)
            ->assertCanSeeTableRecords([$first->id])
            ->assertCanNotSeeTableRecords([$courses->last()->id])
            ->assertSee(route('admin.courses.show', $first->id));
    }

    public function test_probe_calls_same_reconciliation_owner_only_after_an_authorized_action(): void
    {
        $course = Course::query()->forceCreate(['tenant_id' => 1, 'name_ar' => 'كورس الفحص', 'is_coming_soon' => true]);
        $guid = 'a3cc17a0-4b61-4e59-a4dc-947eabf36790';
        $lesson = Lesson::query()->create(['list_id' => $course->id, 'title_ar' => 'مقطع يحتاج متابعة', 'video_source_type' => 'bunny', 'bunny_video_id' => $guid]);
        $bunny = Mockery::mock(BunnyService::class);
        $bunny->shouldReceive('inspectRemoteVideo')->once()->with($guid)->andReturn(['state' => 'ok', 'http_status' => 200, 'details' => [
            'guid' => $guid, 'videoLibraryId' => 123, 'status' => 4, 'length' => 75, 'availableResolutions' => '720p,480p', 'thumbnailFileName' => 'thumbnail.jpg',
        ]]);
        $delivery = Mockery::mock(BunnyDeliveryService::class);
        $delivery->shouldReceive('videoPlayback')->once()->with($guid)->andReturn(['url' => 'https://media.example/playlist.m3u8']);
        Http::fake(['https://media.example/playlist.m3u8' => Http::response("#EXTM3U\n#EXT-X-TARGETDURATION:6\n#EXTINF:6.0,\nsegments/0001.ts\n#EXT-X-ENDLIST\n", 200)]);
        $this->app->instance(MediaReconciliationService::class, new MediaReconciliationService($bunny, new MediaHealthService($bunny), $delivery));
        Livewire::test(ProductOperations::class)->callAction('probe', ['lesson_id' => $lesson->id])->assertHasNoActionErrors()
            ->assertNotified('الفيديو يعمل لكن توجد تفاصيل تحتاج مراجعة');
        self::assertSame('ready', $lesson->mediaState()->firstOrFail()->status);
        self::assertNotNull($lesson->mediaState()->firstOrFail()->last_reconciled_at);
    }

    public function test_content_operator_cannot_open_or_probe_operations(): void
    {
        $this->actingAs(User::query()->forceCreate(['role' => 'moderator', 'active' => true]), 'web');
        $this->get(ProductOperations::getUrl())->assertForbidden();
    }
}
