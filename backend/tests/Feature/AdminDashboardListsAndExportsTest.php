<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Pages\AppSettings;
use App\Filament\Resources\AuditLogResource;
use App\Filament\Resources\ContactResource;
use App\Filament\Resources\CouponResource;
use App\Filament\Resources\ModeratorResource;
use App\Filament\Resources\OrderResource;
use App\Filament\Resources\StudentProgressResource;
use App\Filament\Resources\StudentResource;
use App\Http\Middleware\RequireAdminMfa;
use App\Models\Contact;
use App\Models\Course;
use App\Models\Order;
use App\Models\User;
use App\Services\AdminContentInventoryReadService;
use App\Services\AdminPaymentOperationsReadService;
use App\Services\AdminStudentProgressReadService;
use App\Services\AdminStudentReadService;
use App\Services\CourseStagedAuthoringService;
use App\Services\WalletService;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\Csv\Reader;
use Tests\TestCase;

final class AdminDashboardListsAndExportsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        Storage::fake('public');
        $this->withoutMiddleware(RequireAdminMfa::class);
    }

    public function test_orders_csv_streams_the_filtered_list_with_formula_safe_cells(): void
    {
        $course = Course::factory()->create(['tenant_id' => 1, 'name_ar' => '=HYPERLINK("x")']);
        $buyerName = 'مشتري "C:\\Rokn\\"';
        $buyer = $this->user('client', ['name' => $buyerName, 'phone' => '201011112222']);
        $other = $this->user('client', ['name' => 'Other Buyer']);
        $kept = $this->order($buyer, $course, ['final_amount' => 120]);
        $this->order($other, $course, ['final_amount' => 999]);

        $response = $this->actingAs($this->user('admin'))
            ->get(route('admin.orders.export', ['amount_max' => 500]));
        $response->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8');
        $csv = $response->streamedContent();
        self::assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $rows = array_map(
            static fn (string $line): array => str_getcsv($line, escape: ''),
            array_filter(explode("\n", substr($csv, 3)))
        );
        self::assertSame('order_id', $rows[0][0]);
        self::assertCount(2, $rows);
        self::assertSame((string) $kept->id, $rows[1][0]);
        self::assertCount(count($rows[0]), $rows[1]);
        self::assertSame($buyerName, $rows[1][3]);
        self::assertSame('201011112222', $rows[1][5]);
        self::assertStringStartsWith("'=", $rows[1][6]);
    }

    public function test_student_and_order_limits_distinguish_an_exact_fit_from_an_omitted_row(): void
    {
        $first = $this->user('client');
        $second = $this->user('client');
        $course = Course::factory()->create(['tenant_id' => 1]);
        $this->order($first, $course, ['final_amount' => 10]);
        $this->order($second, $course, ['final_amount' => 20]);

        foreach ([app(AdminStudentReadService::class), app(AdminPaymentOperationsReadService::class)] as $read) {
            foreach ([1 => true, 2 => false, 3 => false] as $limit => $expectedPartial) {
                $ids = [];
                $partial = $read->eachForExport([], function ($record) use (&$ids): void {
                    $ids[] = $record->id;
                }, $limit);
                self::assertSame($expectedPartial, $partial);
                self::assertCount(min($limit, 2), $ids);
            }
        }
    }

    public function test_orders_csv_uses_ledger_evidence_and_preserves_provider_settlement_kind(): void
    {
        $course = Course::factory()->create(['tenant_id' => 1]);
        $buyer = $this->user('client');
        $wallet = app(WalletService::class);
        $wallet->credit($buyer->id, 40, 'test_reward', (string) Str::uuid());
        $debit = $wallet->debit($buyer->id, 40, 'course_purchase', (string) Str::uuid(), $course);
        $linked = $this->order($buyer, $course, ['final_amount' => 60, 'wallet_transaction_id' => $debit->id]);
        $unlinked = $this->order($buyer, $course, ['final_amount' => 100, 'paid_coins' => 100]);
        $cashOrder = ['final_amount' => 60, 'payment_method' => Order::PAYMENT_METHOD_KASHIER, 'total_coins' => 0, 'gateway_currency' => 'EGP'];
        $settled = $this->order($buyer, $course, $cashOrder + ['gateway_settlement_status' => 'settled',
            'gateway_gross_amount' => 60, 'gateway_fee_amount' => 2.5, 'gateway_net_amount' => 57.5]);
        $test = $this->order($buyer, $course, $cashOrder + ['gateway_settlement_status' => 'test_purchase']);
        $estimate = $this->order($buyer, $course, $cashOrder + ['gateway_settlement_status' => 'catalog_estimate']);

        $csv = $this->actingAs($this->user('admin'))->get(route('admin.orders.export'))->assertOk()->streamedContent();
        $reader = Reader::fromString($csv)->setHeaderOffset(0);
        $rows = collect($reader->getRecords())->keyBy('order_id');
        self::assertSame('40', $rows[$linked->id]['total_coins']);
        self::assertSame('40', $rows[$linked->id]['reward_coins']);
        self::assertSame('1', $rows[$linked->id]['coin_allocation_complete']);
        self::assertEmpty($rows[$unlinked->id]['paid_coins']);
        self::assertSame('0', $rows[$unlinked->id]['coin_allocation_complete']);
        self::assertSame('settled', $rows[$settled->id]['gateway_settlement_status']);
        self::assertSame(60.0, (float) $rows[$settled->id]['gateway_gross_amount']);
        self::assertSame(2.5, (float) $rows[$settled->id]['gateway_fee_amount']);
        self::assertSame(57.5, (float) $rows[$settled->id]['gateway_net_amount']);
        self::assertSame('test_purchase', $rows[$test->id]['gateway_settlement_status']);
        self::assertSame('catalog_estimate', $rows[$estimate->id]['gateway_settlement_status']);
        self::assertEmpty($rows[$estimate->id]['gateway_net_amount']);
    }

    public function test_students_csv_uses_list_filters_and_only_students(): void
    {
        $this->user('client', ['name' => 'Active Learner', 'email' => 'active@rokn.test']);
        $this->user('client', ['name' => 'Paused Learner', 'email' => 'paused@rokn.test', 'active' => false]);
        $admin = $this->user('admin', ['email' => 'owner@rokn.test']);

        $csv = $this->actingAs($admin)->get(route('admin.users.export', ['active' => '1']))
            ->assertOk()->streamedContent();
        self::assertStringContainsString('active@rokn.test', $csv);
        self::assertStringNotContainsString('paused@rokn.test', $csv);
        self::assertStringNotContainsString('owner@rokn.test', $csv);

        $csv = $this->actingAs($admin)->get(route('admin.users.export', ['search' => 'paused@']))
            ->assertOk()->streamedContent();
        self::assertStringContainsString('paused@rokn.test', $csv);
        self::assertStringNotContainsString('active@rokn.test', $csv);
    }

    public function test_exports_are_administrator_only(): void
    {
        $moderator = $this->user('moderator');
        $this->actingAs($moderator)->get(route('admin.orders.export'))->assertForbidden();
        $this->actingAs($moderator)->get(route('admin.users.export'))->assertForbidden();
    }

    public function test_sidebar_links_live_pages_and_dead_pages_are_gone(): void
    {
        $this->actingAs($this->user('admin'))->get(route('admin.coupons.index'))
            ->assertRedirect(CouponResource::getUrl());
        $this->get(CouponResource::getUrl())->assertOk()
            ->assertSee(CouponResource::getUrl(), false)
            ->assertSee(AuditLogResource::getUrl(), false);

        foreach ([
            'admin.urgent-tasks.index', 'admin.urgent-tasks.approve-order', 'admin.urgent-tasks.reject-order',
            'admin.urgent-tasks.activate-student', 'admin.categories.index', 'admin.grades.index',
            'admin.grades.courses', 'admin.feedback.destroy', 'admin.student-progress.statistics',
            'admin.student-progress.compare',
        ] as $name) {
            self::assertNull(Route::getRoutes()->getByName($name), $name);
        }
        foreach (['urgent-tasks', 'grades', 'categories', 'pages/online.blade.php', 'includes/footer.blade.php'] as $view) {
            self::assertFileDoesNotExist(resource_path('views/admin/'.$view));
        }
    }

    public function test_progress_course_filter_lists_each_authored_course_once(): void
    {
        $course = Course::factory()->create(['tenant_id' => 1]);
        $draft = app(CourseStagedAuthoringService::class)->draftFor($course);
        self::assertNotSame($course->id, $draft->id);

        $inventory = app(AdminContentInventoryReadService::class);
        Course::factory()->count(52)->create(['tenant_id' => 1]);
        self::assertCount(50, $inventory->searchCourseOptions(''));
        $courses = $inventory->selectedCourseLabels([$course->id, $draft->id]);

        self::assertContains($course->id, array_keys($courses));
        self::assertNotContains($draft->id, array_keys($courses));
    }

    public function test_course_selectors_search_for_literal_characters_in_both_titles(): void
    {
        $arabic = Course::factory()->create(['tenant_id' => 1, 'name_ar' => 'خصم 50%', 'name_en' => 'Design']);
        $english = Course::factory()->create(['tenant_id' => 1, 'name_ar' => 'تصميم', 'name_en' => 'Design_1!']);
        Course::factory()->create(['tenant_id' => 1, 'name_ar' => 'خصم 500', 'name_en' => 'Design 1']);

        $inventory = app(AdminContentInventoryReadService::class);
        self::assertSame([$arabic->id], array_keys($inventory->searchCourseOptions('50%')));
        self::assertSame([$english->id], array_keys($inventory->searchCourseOptions('_')));
        self::assertSame([$english->id], array_keys($inventory->searchCourseOptions('!')));
    }

    public function test_progress_search_treats_wildcards_literally(): void
    {
        $this->user('client', ['name' => 'Learner 50% off']);
        $this->user('client', ['name' => 'Learner plain']);

        $listing = app(AdminStudentProgressReadService::class)->query(['search' => '50%'])->get();
        self::assertSame(['Learner 50% off'], $listing->pluck('name')->all());
        $listing = app(AdminStudentProgressReadService::class)->query(['search' => '%'])->get();
        self::assertSame(['Learner 50% off'], $listing->pluck('name')->all());
    }

    public function test_phone_numbers_are_isolated_left_to_right_in_rtl_screens(): void
    {
        $admin = $this->user('admin');
        $student = $this->user('client', ['name' => 'Phone Learner', 'phone' => '201055550001']);
        $teacher = $this->user('teacher', ['name' => 'Phone Teacher', 'phone' => '201055550002']);
        $course = Course::factory()->create(['tenant_id' => 1]);
        $order = $this->order($student, $course, ['final_amount' => 50]);
        $contact = Contact::query()->create([
            'name' => 'Phone Contact', 'email' => 'phone-contact@rokn.test',
            'phone' => '201055550003', 'message' => 'رسالة', 'read' => false,
        ]);
        $this->actingAs($admin);

        foreach ([
            'order' => [OrderResource::getUrl('view', ['record' => $order->id]), '201055550001'],
            'progress profile' => [StudentProgressResource::getUrl('view', ['record' => $student]), '201055550001'],
            'progress list' => [StudentProgressResource::getUrl(), '201055550001'],
            'contacts' => [ContactResource::getUrl(), '201055550003'],
            'contact' => [ContactResource::getUrl('view', ['record' => $contact->id]), '201055550003'],
            'student profile' => [StudentResource::getUrl('view', ['record' => $student->id]), '201055550001'],
        ] as $page => [$url, $phone]) {
            $xpath = $this->page($url);
            self::assertGreaterThan(
                0,
                $xpath->query('//*[normalize-space()="'.$phone.'" and ancestor-or-self::*[@dir="ltr"]]')->length,
                $page
            );
        }

        foreach ([
            'moderator form' => ModeratorResource::getUrl('create'),
            'settings' => AppSettings::getUrl(),
        ] as $page => $url) {
            self::assertSame(1, $this->page($url)->query('//input[contains(@id, "phone") and @dir="ltr"]')->length, $page);
        }
    }

    private function page(string $url): DOMXPath
    {
        $document = new DOMDocument;
        @$document->loadHTML('<?xml encoding="utf-8" ?>'.$this->get($url)->assertOk()->getContent());

        return new DOMXPath($document);
    }

    /** @param array<string, mixed> $values */
    private function order(User $user, Course $course, array $values): Order
    {
        return Order::query()->create([
            'user_id' => $user->id, 'course_id' => $course->id,
            'payment_method' => Order::PAYMENT_METHOD_WALLET_COINS,
            'amount' => $values['final_amount'], 'total_coins' => 100,
            'status' => Order::STATUS_APPROVED, 'financial_status' => Order::FINANCIAL_SETTLED,
            'order_ref' => 'ORD-'.Str::upper(Str::random(8)),
            ...$values,
        ]);
    }

    /** @param array<string, mixed> $values */
    private function user(string $role, array $values = []): User
    {
        return User::query()->forceCreate([
            'name' => ucfirst($role), 'email' => Str::uuid().'@rokn.test', 'role' => $role, 'active' => true,
            ...$values,
        ]);
    }
}
