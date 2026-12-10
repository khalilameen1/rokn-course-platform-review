<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Pages\AppSettings;
use App\Filament\Pages\ContentWorkspace;
use App\Filament\Pages\CourseCatalogue;
use App\Filament\Resources\CourseCodeResource;
use App\Filament\Resources\OrderResource;
use App\Filament\Resources\OrderResource\Pages\ListOrders;
use App\Filament\Resources\OrderResource\Pages\ViewOrder;
use App\Filament\Resources\ProjectSubmissionResource;
use App\Livewire\CourseOutline;
use App\Models\Classification;
use App\Models\Course;
use App\Models\CourseCode;
use App\Models\CourseModule;
use App\Models\CourseSection;
use App\Models\FeedbackReport;
use App\Models\Order;
use App\Models\Package;
use App\Models\PaymentReconciliationFinding;
use App\Models\Project;
use App\Models\ProjectSubmission;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\RendersAdminPages;
use Tests\TestCase;

/**
 * Formerly a source reader of the dashboard Blade files. The same contracts
 * are checked on the pages the dashboard serves.
 */
final class AdminDashboardViewTest extends TestCase
{
    use RefreshDatabase;
    use RendersAdminPages;

    public function test_dashboard_pages_render_without_inline_styles_inside_admin_markup(): void
    {
        $admin = $this->dashboardUser('admin');
        $course = $this->draftCourse();
        $student = $this->dashboardUser('client');
        $order = $this->packageOrder($student);
        $code = CourseCode::query()->forceCreate([
            'tenant_id' => 1, 'code' => 'VIEW-CODE', 'name' => 'دفعة', 'type' => 'course',
            'course_id' => $course->id, 'max_uses' => 5, 'is_active' => true,
        ]);
        $feedback = FeedbackReport::query()->create([
            'public_id' => (string) Str::ulid(), 'category' => 'bug', 'status' => 'new',
            'priority' => 'normal', 'message' => 'بلاغ', 'version' => 1,
        ]);
        $submission = $this->projectSubmission($student);
        PaymentReconciliationFinding::query()->create([
            'provider' => 'kashier', 'order_ref' => 'ORDER-VIEW-1',
            'fingerprint' => hash('sha256', 'ORDER-VIEW-1'), 'kind' => 'provider_unavailable',
            'local_status' => 'approved', 'local_financial_status' => 'review_required',
            'provider_status' => 'reversed', 'provider_transaction_id' => 'TXN-VIEW-1',
            'state' => PaymentReconciliationFinding::STATE_OPEN, 'attempts' => 1,
            'first_seen_at' => now()->subHour(), 'last_seen_at' => now(),
            'evidence' => ['provider_status' => 'reversed'],
        ]);

        $pages = [
            'courses list' => route('admin.courses.index'),
            'course details' => route('admin.courses.show', $course),
            'course create' => route('admin.courses.create'),
        ];
        foreach ($pages as $page => $url) {
            $xpath = $this->dom((string) $this->adminGet($admin, $url)->assertOk()->getContent());
            self::assertSame(1, $xpath->query('//main')->length, $page);
            $this->assertWorkspaceStyleAttributes($xpath, $page);
        }
        $this->adminGet($admin, route('admin.settings'))->assertRedirect(AppSettings::getUrl());
        $this->adminGet($admin, AppSettings::getUrl())->assertOk();
        $this->adminGet($admin, route('admin.project-submissions.index'))->assertRedirect(ProjectSubmissionResource::listUrl());
        $this->adminGet($admin, route('admin.course-codes.index'))->assertRedirect(CourseCodeResource::listUrl());
        $this->adminGet($admin, CourseCodeResource::getUrl())->assertOk()->assertSee($code->code);
        $this->adminGet($admin, route('admin.course-codes.show', $code))->assertRedirect(CourseCodeResource::getUrl('view', ['record' => $code->id]));
        $this->adminGet($admin, CourseCodeResource::getUrl('view', ['record' => $code->id]))->assertOk()->assertSee($code->code);
        $this->adminGet($admin, route('admin.course-codes.create'))->assertRedirect(CourseCodeResource::getUrl('create'));
        $this->adminGet($admin, route('admin.course-codes.edit', $code))->assertRedirect(CourseCodeResource::getUrl('edit', ['record' => $code->id]));
        $this->adminGet($admin, ProjectSubmissionResource::getUrl())->assertOk()->assertSee($submission->public_id);
        $this->adminGet($admin, route('admin.project-submissions.show', $submission))
            ->assertRedirect(ProjectSubmissionResource::getUrl('view', ['record' => $submission]));
        $this->adminGet($admin, ProjectSubmissionResource::getUrl('view', ['record' => $submission]))->assertOk()->assertSee($submission->public_id);

        $moderator = $this->dashboardUser('moderator');
        $this->adminGet($moderator, route('admin.dashboard'))->assertRedirect(ContentWorkspace::getUrl(['page' => 1]));
        $this->adminGet($moderator, ContentWorkspace::getUrl())->assertOk()->assertSee('ملخص المحتوى');
    }

    public function test_mfa_pages_use_the_admin_auth_layout(): void
    {
        $admin = $this->dashboardUser('admin');
        $setup = $this->adminGet($admin, route('admin.mfa.setup'))->assertOk()->getContent();

        $admin->forceFill(['two_factor_secret' => Crypt::encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now()])->save();
        $challenge = $this->adminGet($admin, route('admin.mfa.challenge'))->assertOk()->getContent();

        $this->flushSession();
        $codes = $this->actingAs($admin, 'web')
            ->withSession(['admin_mfa_new_recovery_codes_ciphertext' => Crypt::encryptString(json_encode(['AAAA-BBBB', 'CCCC-DDDD']))])
            ->get(route('admin.mfa.backup-codes'))
            ->assertOk()
            ->assertSee('AAAA-BBBB')
            ->getContent();

        foreach (['setup' => $setup, 'challenge' => $challenge, 'recovery codes' => $codes] as $page => $html) {
            $xpath = $this->dom((string) $html);
            self::assertSame(1, $xpath->query('//main[contains(@class,"fi-simple-main")]')->length, $page);
            self::assertSame(0, $xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " modern-sidebar ")]')->length, $page);
            self::assertSame(0, $xpath->query('//main//style')->length, $page);
        }
    }

    public function test_course_studio_editor_renders_its_settings_form_and_behaviour(): void
    {
        $admin = $this->dashboardUser('admin');
        $course = $this->draftCourse();
        Classification::query()->create(['name_ar' => 'تصميم', 'name_en' => 'Design']);
        User::query()->forceCreate(['name_ar' => 'المحاضر', 'role' => 'teacher', 'active' => true, 'email' => 'teacher@rokn.test']);
        $html = (string) $this->adminGet($admin, route('admin.courses.show', $course))->assertOk()->getContent();
        $xpath = $this->dom($html);

        $this->assertLinksStylesheet($html, 'course-editor.css', 'course studio');
        self::assertStringNotContainsString('select2.min.', $html);
        self::assertSame(1, $xpath->query('//*[@role="dialog" and @id="studioCoursePanel" and contains(concat(" ", normalize-space(@class), " "), " course-editor ")]')->length);
        $form = '//form[@id="studioCourseForm"]';
        foreach (['classification_ids[]', 'teacher_ids[]', 'access_plans[basic][price_egp]'] as $field) {
            self::assertGreaterThan(0, $xpath->query($form.'//*[@name="'.$field.'"]')->length, $field);
        }
        self::assertSame(1, $xpath->query($form.'//input[@name="image" and @aria-label="صورة الكورس" and @accept]')->length);
        self::assertSame(1, $xpath->query($form.'//input[@id="image" and @type="file"]')->length);
        self::assertSame(0, $xpath->query('//*[contains(@onclick, "getElementById(\'image\')")]')->length);
        self::assertContains('admin/assets/js/course-studio-picker.js', $this->linkedLocalAssets($html));
    }

    public function test_course_sections_use_the_native_outline_and_the_bulk_upload_queue(): void
    {
        $admin = $this->dashboardUser('admin');
        $course = $this->draftCourse();
        $html = (string) $this->adminGet($admin, route('admin.courses.show', $course))->assertOk()->getContent();
        $xpath = $this->dom($html);

        self::assertSame(1, $xpath->query('//*[@data-native-course-outline]')->length);
        self::assertSame(1, $xpath->query('//*[@id="studioReelQueue"]')->length);
        self::assertContains('admin/assets/js/course-studio-queued-lesson.js', $this->linkedLocalAssets($html));
        self::assertNull(Route::getRoutes()->getByName('admin.course-sections.create'));
    }

    public function test_admin_runtime_assets_are_cache_busted_by_the_deployed_file(): void
    {
        $html = (string) $this->adminGet($this->dashboardUser('admin'), route('admin.courses.create'))->assertOk()->getContent();
        self::assertStringNotContainsString('select2.min.', $html);
        $sources = [];
        foreach ($this->dom($html)->query('//script/@src') as $src) {
            $sources[] = (string) $src->nodeValue;
        }

        foreach (['js/app.js', 'admin/assets/js/request.js'] as $path) {
            self::assertContains(asset($path).'?v='.filemtime(public_path($path)), $sources, $path);
        }
    }

    public function test_order_screens_keep_their_filters_actions_and_evidence_viewers(): void
    {
        $admin = $this->dashboardUser('admin');
        $order = $this->packageOrder($this->dashboardUser('client'), [
            'financial_status' => Order::FINANCIAL_REVIEW_REQUIRED,
            'status' => Order::STATUS_APPROVED,
            'payment_screenshot' => 'payment-evidence/receipt.jpg',
        ]);

        $this->adminGet($admin, route('admin.orders.index'))->assertRedirect(OrderResource::listUrl());
        Filament::setCurrentPanel(Filament::getPanel('operations'));
        Livewire::test(ListOrders::class)
            ->callTableAction('receipt', $order)->assertSee('إيصال الدفع');

        $this->adminGet($admin, route('admin.orders.show', $order))->assertRedirect(OrderResource::getUrl('view', ['record' => $order->id]));
        Livewire::test(ViewOrder::class, ['record' => $order->id])->mountAction('resolve')
            ->assertFormFieldExists('resolution')->assertFormFieldExists('note')->assertSee('إيصال الدفع');
    }

    public function test_course_create_is_a_thin_shell_that_enters_the_studio(): void
    {
        $html = (string) $this->adminGet($this->dashboardUser('admin'), route('admin.courses.create'))->assertOk()->getContent();
        $xpath = $this->dom($html);
        $form = '//form[@id="courseForm" and @action="'.route('admin.courses.store').'"]';

        self::assertSame(1, $xpath->query($form)->length);
        foreach (['name_ar', 'authoring_request_id', 'certificate_text_template_key'] as $field) {
            self::assertGreaterThan(0, $xpath->query($form.'//*[@name="'.$field.'"]')->length, $field);
        }
        self::assertSame(0, $xpath->query('//*[@name="image" or starts-with(@name, "access_plans")]')->length);
        self::assertSame(0, $xpath->query('//*[@id="studioCoursePanel"]')->length);
        // Refresh recovery is exercised in the real browser, not inferred from script bytes.
        self::assertSame(1, $xpath->query($form.'//*[@name="authoring_request_id"]')->length);
        self::assertNotContains('admin/assets/css/course-create.css', $this->linkedLocalAssets($html));
    }

    public function test_ai_policy_is_owned_by_admin_settings_not_course_authoring(): void
    {
        $admin = $this->dashboardUser('admin');
        $this->adminGet($admin, route('admin.settings'))->assertRedirect(AppSettings::getUrl());
        Filament::setCurrentPanel(Filament::getPanel('operations'));
        $settings = Livewire::test(AppSettings::class);
        foreach (['chat_enabled', 'project_feedback_level'] as $policy) {
            $settings->assertFormFieldExists('ai_plan_policy.basic.'.$policy);
        }

        $course = $this->draftCourse();
        foreach ([route('admin.courses.create'), route('admin.courses.show', $course)] as $url) {
            $xpath = $this->dom((string) $this->adminGet($admin, $url)->assertOk()->getContent());
            self::assertSame(0, $xpath->query('//*[contains(@class, "ai-settings") or contains(@id, "ai-settings")]')->length, $url);
            self::assertSame(0, $xpath->query('//*[contains(@name, "[chat_enabled]") or contains(@name, "[project_feedback_level]")]')->length, $url);
        }
        // Further AI budget fields: ModeratorCourseCommercialPrivacyTest::test_course_editor_never_exposes_global_ai_policy_controls.
    }

    public function test_project_authoring_contains_content_not_ai_policy(): void
    {
        $course = $this->draftCourse();
        $module = $course->modules()->create(['order' => 1]);
        $this->actingAs($this->dashboardUser('admin'), 'web');

        $editor = Livewire::test(CourseOutline::class, ['course' => $course])
            ->mountAction('project', ['module' => $module->id])
            ->assertFormFieldIsVisible('project_requirements_ar');

        foreach (['submission_max_files', 'ai_prompt', 'ai_model_type', 'temperature', 'tokens_number', 'passing_score', 'fallback_review_delay_seconds'] as $field) {
            $editor->assertFormFieldDoesNotExist($field);
        }
    }

    public function test_course_screens_keep_their_list_actions_and_studio_regions(): void
    {
        $admin = $this->dashboardUser('admin');
        $course = $this->draftCourse();

        $html = (string) $this->adminGet($admin, route('admin.courses.index'))->assertOk()->getContent();
        $index = $this->dom($html);
        self::assertSame(1, $index->query('//form[@action="'.route('admin.courses.destroy', $course->id).'"]')->length);
        self::assertSame(1, $index->query('//button[@data-archive-form="deleteForm'.$course->id.'"]')->length);
        self::assertSame(1, $index->query('//button[contains(@class,"btn-cancel") and @autofocus and @type="button"]')->length);

        $studio = $this->dom((string) $this->adminGet($admin, route('admin.courses.show', $course))->assertOk()->getContent());
        self::assertGreaterThan(0, $studio->query('//*[@id="courseStudio"]')->length);
        self::assertSame(1, $studio->query('//header[contains(concat(" ", normalize-space(@class), " "), " course-workspace ")]')->length);
        self::assertSame(1, $studio->query('//script[@id="courseAuthoringGraph"]')->length);
        // The studio is the only editor: no embedded or retired editor pages.
        self::assertSame(0, $studio->query('//iframe')->length);
        foreach ([route('admin.courses.edit', $course), route('admin.courses.pdfs.index', $course)] as $retired) {
            self::assertSame(0, $studio->query('//a[@href="'.$retired.'"]')->length, $retired);
        }
    }

    public function test_catalogue_confirms_the_same_removal_action_that_preserves_historical_orders(): void
    {
        $legacy = $this->draftCourse();
        $legacy->update(['name_ar' => 'كورس له طلب قديم', 'is_catalog_visible' => true]);
        $order = Order::query()->forceCreate([
            'user_id' => $this->dashboardUser('client')->id,
            'course_id' => $legacy->id,
            'payment_method' => Order::PAYMENT_METHOD_WALLET_COINS,
            'status' => Order::STATUS_APPROVED,
            'amount' => 100,
            'final_amount' => 100,
        ]);
        $draft = $this->draftCourse();
        $catalogue = route('admin.courses.index');
        $admin = $this->dashboardUser('admin');
        $index = $this->dom((string) $this->adminGet($admin, $catalogue)->assertOk()->getContent());
        $legacyAction = route('admin.courses.destroy', $legacy);
        $draftAction = route('admin.courses.destroy', $draft);

        self::assertSame('إخفاء الكورس', $index->evaluate('normalize-space(//form[@action="'.$legacyAction.'"]//button[@type="submit"])'));
        self::assertSame('نقل إلى الأرشيف', $index->evaluate('normalize-space(//form[@action="'.$draftAction.'"]//button[@type="submit"])'));

        $this->delete($legacyAction, ['authoring_version' => $legacy->authoring_version])->assertRedirect($catalogue);
        $this->delete($draftAction, ['authoring_version' => $draft->authoring_version])->assertRedirect($catalogue);
        self::assertFalse($legacy->refresh()->trashed());
        self::assertFalse($legacy->is_catalog_visible);
        self::assertSame($legacy->id, $order->refresh()->course_id);
        $this->assertSoftDeleted($draft);

        $after = $this->dom((string) $this->adminGet($admin, $catalogue)->assertOk()->getContent());
        self::assertSame(0, $after->query('//form[@action="'.$legacyAction.'"]')->length);
    }

    public function test_course_catalogue_filters_results_from_a_bookmark_and_after_edits(): void
    {
        $admin = $this->dashboardUser('admin');
        $design = Classification::query()->create(['name_ar' => 'تصميم', 'name_en' => 'Design']);
        $course = $this->draftCourse();
        $course->classifications()->attach($design);
        $other = $this->draftCourse();
        $other->update(['name_ar' => 'تصوير']);
        $archived = $this->draftCourse();
        $archived->delete();

        $this->actingAs($admin, 'web');
        Filament::setCurrentPanel(Filament::getPanel('operations'));
        $page = Livewire::withQueryParams(['classification_id' => (string) $design->id, 'search' => 'الاستوديو'])
            ->test(CourseCatalogue::class);
        $ids = fn (): array => $page->instance()->getTableRecords()->getCollection()->keys()->all();
        self::assertSame([$course->id], $ids());
        $page->resetTableFilters()->searchTable('تصوير');
        self::assertSame([$other->id], $ids());
        $page->searchTable('')->filterTable('state', 'archived');
        self::assertSame([$archived->id], $ids());
        $page->filterTable('state', 'all')->filterTable('classification_id', $design->id);
        self::assertSame([$course->id], $ids());
    }

    private function draftCourse(): Course
    {
        return Course::query()->forceCreate([
            'tenant_id' => 1, 'name_ar' => 'كورس الاستوديو', 'price' => 100,
            'is_coming_soon' => true, 'is_catalog_visible' => false, 'authoring_version' => 1,
        ]);
    }

    /** @param array<string, mixed> $overrides */
    private function packageOrder(User $student, array $overrides = []): Order
    {
        $package = Package::query()->create(['name_ar' => 'باقة', 'name_en' => 'Package', 'price' => 100, 'coins' => 400]);

        return Order::query()->forceCreate([
            'user_id' => $student->id, 'package_id' => $package->id, 'package_coins' => 400,
            'payment_method' => Order::PAYMENT_METHOD_WALLET_COINS, 'amount' => 100, 'final_amount' => 100,
            'total_coins' => 400, 'status' => Order::STATUS_PENDING, 'financial_status' => Order::FINANCIAL_PENDING,
            'order_ref' => 'ORD-'.Str::upper(Str::random(8)),
            ...$overrides,
        ]);
    }

    private function projectSubmission(User $student): ProjectSubmission
    {
        $course = Course::query()->forceCreate([
            'tenant_id' => 1, 'name_ar' => 'كورس المشروع', 'is_coming_soon' => false,
            'is_catalog_visible' => true, 'authoring_version' => 1,
        ]);
        $project = Project::query()->create(['requirements_text' => 'نفذ المشروع', 'ai_prompt' => 'قيّم', 'passing_score' => 50]);
        $module = CourseModule::query()->create(['course_id' => $course->id, 'title_ar' => 'الوحدة', 'order' => 1]);
        CourseSection::query()->create([
            'course_id' => $course->id, 'module_id' => $module->id, 'title' => 'المشروع',
            'section_type' => 'project', 'sectionable_type' => Project::class,
            'sectionable_id' => $project->id, 'order' => 1,
        ]);

        return ProjectSubmission::query()->create([
            'public_id' => (string) Str::uuid(), 'user_id' => $student->id, 'project_id' => $project->id,
            'idempotency_key' => 'dashboard-view', 'submission_text' => 'ناتج المشروع',
            'effort_status' => ProjectSubmission::EFFORT_VALID,
            'review_status' => ProjectSubmission::STATUS_PENDING, 'submitted_at' => now(),
        ]);
    }
}
