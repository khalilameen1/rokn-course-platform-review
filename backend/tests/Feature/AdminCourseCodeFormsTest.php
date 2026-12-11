<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\CourseCodeResource;
use App\Filament\Resources\CourseCodeResource\Pages\CreateCourseCode;
use App\Filament\Resources\CourseCodeResource\Pages\EditCourseCode;
use App\Filament\Resources\CourseCodeResource\Pages\ViewCourseCode;
use App\Http\Middleware\RequireAdminMfa;
use App\Models\Course;
use App\Models\CourseCode;
use App\Models\User;
use App\Services\CourseCodeEligibilityService;
use App\Services\CourseStagedAuthoringService;
use App\Support\BusinessClock;
use App\Support\CourseCodeRejection;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\ProductionCourseCodeSchema;
use Tests\TestCase;

final class AdminCourseCodeFormsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        ProductionCourseCodeSchema::applySqliteBridge();
        $this->withoutMiddleware(RequireAdminMfa::class);
        $this->actingAs(User::query()->forceCreate(['name_ar' => 'مدير الاختبار', 'role' => 'admin', 'active' => true]), 'web');
        Filament::setCurrentPanel(Filament::getPanel('operations'));
    }

    public function test_single_code_receipt_and_cairo_wall_time_round_trip(): void
    {
        $fields = $this->fields();
        $page = Livewire::test(CreateCourseCode::class)
            ->assertFormFieldDoesNotExist('number_of_codes')->assertFormFieldDoesNotExist('allowed_email_domains')
            ->assertFormFieldDoesNotExist('is_grant')
            ->fillForm($fields)->call('create')->assertHasNoFormErrors();
        self::assertSame(1, CourseCode::query()->count());
        self::assertSame(1, DB::table('admin_authoring_create_intents')->where('status', 'completed')->count());
        // A repeated delivery must replay the completed receipt, not create another code.
        $page->call('create')->assertHasNoFormErrors();
        self::assertSame(1, CourseCode::query()->count());
        $code = CourseCode::query()->firstOrFail();
        self::assertNull($code->allowed_email_domains);
        self::assertTrue($code->is_grant);
        self::assertSame(BusinessClock::localInputToUtc($fields['start_date'])->getTimestamp(), $code->start_date->getTimestamp());
        Livewire::test(EditCourseCode::class, ['record' => $code->id])->assertSet('data.start_date', $fields['start_date'])
            ->fillForm(['name' => 'الكود المعتمد'])->call('save')->assertHasNoFormErrors();
        self::assertSame('الكود المعتمد', $code->fresh()->name);
        self::assertSame($fields['start_date'], BusinessClock::forDateTimeInput($code->fresh()->start_date));
    }

    public function test_legacy_arabic_separator_accepts_both_verified_domains_only(): void
    {
        $fields = $this->fields();
        $course = Course::findOrFail($fields['course_id']);
        $course->forceFill(['sections_exists' => true, 'is_catalog_visible' => true, 'is_coming_soon' => false]);
        $code = CourseCode::create(['type' => 'course', 'course_id' => $course->id, 'is_active' => true,
            'max_uses' => 4, 'code' => 'TWOSITES', 'allowed_email_domains' => ['cu.edu.eg،asu.edu.eg']]);
        Livewire::test(ViewCourseCode::class, ['record' => $code->id])->assertSee('cu.edu.eg');
        Livewire::test(EditCourseCode::class, ['record' => $code->id])
            ->assertFormFieldDoesNotExist('allowed_email_domains')
            ->fillForm(['name' => 'الكود القديم'])->set('data.is_grant', true)->set('data.allowed_email_domains', [])
            ->call('save')->assertHasNoFormErrors();
        $code->refresh();
        self::assertSame('الكود القديم', $code->name);
        self::assertSame(['cu.edu.eg،asu.edu.eg'], $code->allowed_email_domains);
        self::assertFalse($code->is_grant);

        $rules = app(CourseCodeEligibilityService::class);
        foreach (['cu.edu.eg', 'asu.edu.eg', 'elsewhere.test'] as $domain) {
            $user = User::query()->forceCreate(['role' => 'client', 'email' => 'student@'.$domain, 'email_verified_at' => now()]);
            $expected = $domain === 'elsewhere.test' ? CourseCodeRejection::EMAIL_NOT_ELIGIBLE : null;
            self::assertSame($expected, $rules->assess($code, $user, null, $course)['rejection']);
        }
    }

    public function test_native_rules_reject_bounds_past_start_and_reversed_dates_before_creating_a_code(): void
    {
        $fields = $this->fields();
        Livewire::test(CreateCourseCode::class)->fillForm([...$fields, 'max_uses' => 0])
            ->call('create')->assertHasFormErrors(['max_uses' => 'min']);
        Livewire::test(CreateCourseCode::class)->fillForm([...$fields, 'start_date' => BusinessClock::now()->subDay()->format('Y-m-d\TH:i')])
            ->call('create')->assertHasFormErrors(['start_date' => 'after_or_equal']);
        Livewire::test(CreateCourseCode::class)->fillForm([...$fields, 'expiry_date' => $fields['start_date']])
            ->call('create')->assertHasFormErrors(['expiry_date' => 'after']);
        self::assertSame(0, CourseCode::query()->count());
        Livewire::test(CreateCourseCode::class)->fillForm([...$fields, 'start_date' => null])
            ->call('create')->assertHasNoFormErrors();
        self::assertSame(1, CourseCode::query()->count());
    }

    public function test_used_contract_cannot_change_but_can_be_named_and_disabled(): void
    {
        Livewire::test(CreateCourseCode::class)->fillForm($this->fields())->call('create')->assertHasNoFormErrors();
        $code = CourseCode::query()->sole();
        $code->forceFill(['used_count' => 2])->save();
        $code->forceFill(['start_date' => $code->start_date->copy()->second(37)])->saveQuietly();
        Livewire::test(EditCourseCode::class, ['record' => $code->id])
            ->assertFormFieldDoesNotExist('is_grant')->assertFormFieldIsDisabled('course_id')
            ->assertFormFieldDoesNotExist('allowed_email_domains')->assertFormFieldIsDisabled('start_date')
            ->fillForm(['name' => 'تعديل كود مستخدم'])->call('save')->assertHasNoFormErrors();
        self::assertSame(37, $code->fresh()->start_date->second);
        self::assertTrue($code->fresh()->is_grant);
        Livewire::test(EditCourseCode::class, ['record' => $code->id])->fillForm(['max_uses' => 1])
            ->call('save')->assertHasFormErrors(['max_uses' => 'min']);
        Livewire::test(EditCourseCode::class, ['record' => $code->id])->fillForm(['name' => 'الأرشيف', 'is_active' => false])
            ->call('save')->assertHasNoFormErrors();
        self::assertFalse($code->fresh()->is_active);
        self::assertSame('الأرشيف', $code->fresh()->name);
    }

    public function test_stale_edits_and_revision_targets_never_overwrite_canonical_codes(): void
    {
        $fields = $this->fields();
        Livewire::test(CreateCourseCode::class)->fillForm($fields)->call('create')->assertHasNoFormErrors();
        $code = CourseCode::query()->sole();
        $editor = Livewire::test(EditCourseCode::class, ['record' => $code->id]);
        $code->update(['name' => 'الأحدث']);
        $editor->fillForm(['name' => 'قديم'])->call('save')->assertNotified('تغيّر الكود أثناء التعديل');
        self::assertSame('الأحدث', $code->fresh()->name);
        $revision = app(CourseStagedAuthoringService::class)->draftFor(Course::query()->findOrFail($fields['course_id']));
        Livewire::test(CreateCourseCode::class)->fillForm([...$fields, 'course_id' => $revision->id])
            ->call('create')->assertHasFormErrors(['course_id']);
        self::assertSame(1, CourseCode::query()->count());
    }

    public function test_old_bookmarks_redirect_and_roles_cannot_bypass_native_writers(): void
    {
        Livewire::test(CreateCourseCode::class)->fillForm($this->fields())->call('create')->assertHasNoFormErrors();
        $code = CourseCode::query()->sole();
        $this->get(route('admin.course-codes.create'))->assertRedirect(CourseCodeResource::getUrl('create'));
        $this->get(route('admin.course-codes.edit', $code))->assertRedirect(CourseCodeResource::getUrl('edit', ['record' => $code->id]));
        $code->update(['type' => 'lesson', 'is_active' => false]);
        Livewire::test(EditCourseCode::class, ['record' => $code->id])->assertForbidden();
        auth('web')->user()->forceFill(['role' => 'moderator'])->save();
        Livewire::test(CreateCourseCode::class)->assertForbidden();
        Livewire::test(EditCourseCode::class, ['record' => $code->id])->assertForbidden();
    }

    private function fields(): array
    {
        $course = Course::query()->forceCreate(['tenant_id' => 1, 'name_ar' => 'كورس المنحة', 'authoring_version' => 1]);

        return ['type' => 'course', 'name' => 'كود الاختبار', 'course_id' => $course->id, 'max_uses' => 10,
            'start_date' => BusinessClock::now()->addDay()->format('Y-m-d\TH:i'),
            'expiry_date' => BusinessClock::now()->addDays(2)->format('Y-m-d\TH:i')];
    }
}
