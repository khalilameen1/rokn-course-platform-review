<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\ProjectSubmissionResource;
use App\Filament\Resources\ProjectSubmissionResource\Pages\ListProjectSubmissions;
use App\Filament\Resources\ProjectSubmissionResource\Pages\ViewProjectSubmission;
use App\Http\Middleware\RequireAdminMfa;
use App\Models\Course;
use App\Models\CourseModule;
use App\Models\CourseSection;
use App\Models\Project;
use App\Models\ProjectSubmission;
use App\Models\StaffRole;
use App\Models\User;
use App\Services\AdminProjectSubmissionReviewReadService;
use App\Services\ProjectSubmissionReviewService;
use App\Services\StaffRoleService;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

final class ModeratorProjectReviewPrivacyTest extends TestCase
{
    use RefreshDatabase;

    public function test_moderator_can_review_projects_without_receiving_student_identity(): void
    {
        [$moderator, $student, $submission] = $this->records();
        $this->withoutMiddleware(RequireAdminMfa::class);

        $this->actingAs($moderator)
            ->get(route('admin.project-submissions.index'))
            ->assertRedirect(ProjectSubmissionResource::listUrl());
        $this->get(ProjectSubmissionResource::getUrl())->assertOk()
            ->assertSee($submission->public_id)
            ->assertDontSee($student->name_ar)
            ->assertDontSee($student->email);

        $this->actingAs($moderator)
            ->get(ProjectSubmissionResource::getUrl('view', ['record' => $submission]))
            ->assertOk()
            ->assertSee($submission->public_id)
            ->assertSee('هوية مخفية')
            ->assertDontSee($student->name_ar)
            ->assertDontSee($student->email);

        Filament::setCurrentPanel(Filament::getPanel('operations'));
        Livewire::test(ListProjectSubmissions::class)->searchTable($student->email)->assertCanNotSeeTableRecords([$submission]);
    }

    public function test_administrator_direct_request_keeps_identity_search_and_display(): void
    {
        [$moderator, $student, $submission] = $this->records();
        $administrator = $this->dashboardUser('admin', 'owner@example.test', 'مالك ركن');
        $this->withoutMiddleware(RequireAdminMfa::class);

        $this->actingAs($administrator)
            ->get(route('admin.project-submissions.index', ['search' => $student->email]))
            ->assertRedirect(ProjectSubmissionResource::listUrl(['search' => $student->email]));
        $this->get(ProjectSubmissionResource::listUrl(['search' => $student->email]))->assertOk()
            ->assertSee($submission->public_id)
            ->assertSee($student->name_ar)
            ->assertSee($student->email);
    }

    public function test_active_moderator_can_decide_a_submission(): void
    {
        [$moderator, $student, $submission] = $this->records();
        $this->withoutMiddleware(RequireAdminMfa::class);

        $this->actingAs($moderator, 'web');
        Filament::setCurrentPanel(Filament::getPanel('operations'));
        Livewire::test(ViewProjectSubmission::class, ['record' => $submission->public_id])
            ->callAction('reject', ['feedback' => 'أعد رفع لقطة واضحة للنتيجة'])->assertHasNoActionErrors();

        $submission->refresh();
        self::assertSame(ProjectSubmission::STATUS_NEEDS_RESUBMISSION, $submission->review_status);
        self::assertSame($moderator->id, $submission->reviewed_by);
    }

    public function test_rejection_requires_feedback_and_cannot_change_the_submission_without_it(): void
    {
        [$moderator, , $submission] = $this->records();
        $this->withoutMiddleware(RequireAdminMfa::class);
        $before = $submission->fresh()->getRawOriginal();
        $this->actingAs($moderator, 'web');
        Filament::setCurrentPanel(Filament::getPanel('operations'));
        Livewire::test(ViewProjectSubmission::class, ['record' => $submission->public_id])
            ->callAction('reject', ['feedback' => ''])->assertHasActionErrors(['feedback' => 'required']);
        self::assertSame($before, $submission->fresh()->getRawOriginal());
    }

    public function test_finance_profile_cannot_use_the_project_review_writer_despite_legacy_admin_flag(): void
    {
        [, , $submission] = $this->records();
        $owner = $this->dashboardUser('admin', 'project-owner@roles.test', 'المالك');
        $finance = $this->dashboardUser('admin', 'project-finance@roles.test', 'المالية');
        $roles = app(StaffRoleService::class);
        $roles->seedDefaults();
        $roles->assign($owner, $finance->id, [(int) StaffRole::findByName('finance', 'web')->id]);
        try {
            app(ProjectSubmissionReviewService::class)->reviewByStaff($submission, $finance, false, 'لا يملك إدارة مراجعة المشاريع');
            self::fail('A finance-only permission profile must not write project review decisions.');
        } catch (AuthorizationException) {
            self::assertSame(ProjectSubmission::STATUS_PENDING, $submission->fresh()->review_status);
        }
    }

    public function test_assigned_content_editor_cannot_read_identity_using_legacy_admin_flag(): void
    {
        [, $student, $submission] = $this->records();
        $owner = $this->dashboardUser('admin', 'editor-owner@roles.test', 'المالك');
        $editor = $this->dashboardUser('admin', 'project-editor@roles.test', 'محرر المحتوى');
        $roles = app(StaffRoleService::class);
        $roles->seedDefaults();
        $roles->assign($owner, $editor->id, [(int) StaffRole::findByName('content_editor', 'web')->id]);
        $this->withoutMiddleware(RequireAdminMfa::class);
        $this->actingAs($editor, 'web')->get(ProjectSubmissionResource::getUrl())->assertOk()
            ->assertSee($submission->public_id)->assertDontSee($student->email)->assertDontSee($student->name_ar);
        $this->get(ProjectSubmissionResource::getUrl('view', ['record' => $submission]))->assertOk()
            ->assertSee('هوية مخفية')->assertDontSee($student->email)->assertDontSee($student->name_ar);
        Filament::setCurrentPanel(Filament::getPanel('operations'));
        Livewire::test(ListProjectSubmissions::class)->searchTable($student->email)->assertCanNotSeeTableRecords([$submission]);
    }

    public function test_native_queue_filters_literal_course_search_and_has_only_review_links(): void
    {
        [$reviewer, $student, $pending] = $this->records();
        $pending->project->section->course->forceFill(['name_ar' => 'Design_100%'])->save();
        $passed = ProjectSubmission::query()->create(['public_id' => (string) Str::uuid(), 'user_id' => $student->id,
            'project_id' => $pending->project_id, 'idempotency_key' => 'passed-fixture', 'review_status' => 'passed', 'effort_status' => 'valid', 'submitted_at' => now()]);
        $rejected = ProjectSubmission::query()->create(['public_id' => (string) Str::uuid(), 'user_id' => $student->id,
            'project_id' => $pending->project_id, 'idempotency_key' => 'rejected-fixture', 'review_status' => 'needs_resubmission', 'effort_status' => 'valid', 'submitted_at' => now()]);
        $this->actingAs($reviewer, 'web');
        Filament::setCurrentPanel(Filament::getPanel('operations'));
        $page = Livewire::test(ListProjectSubmissions::class)->assertCanSeeTableRecords([$pending, $passed, $rejected]);
        $page->filterTable('review_status', 'pending')->assertCanSeeTableRecords([$pending])->assertCanNotSeeTableRecords([$passed, $rejected]);
        $page->filterTable('review_status', 'passed')->assertCanSeeTableRecords([$passed])->assertCountTableRecords(1);
        $page->filterTable('review_status', 'needs_resubmission')->assertCanSeeTableRecords([$rejected])->assertCountTableRecords(1);
        $page->filterTable('review_status', null)->searchTable('_100%')->assertCountTableRecords(3)
            ->assertTableActionHasUrl('review', ProjectSubmissionResource::getUrl('view', ['record' => $pending]), $pending);
        $page->searchTable('_1000')->assertCountTableRecords(0);
        self::assertFalse(ProjectSubmissionResource::canCreate());
        self::assertFalse(ProjectSubmissionResource::canEdit($pending));
        self::assertFalse(ProjectSubmissionResource::canDelete($pending));

        DB::enableQueryLog();
        DB::flushQueryLog();
        $rows = app(AdminProjectSubmissionReviewReadService::class)->query([], false)->get();
        foreach ($rows as $row) {
            self::assertSame('Design_100%', $row->project->section->course->title);
            self::assertNull($row->user->email);
            self::assertTrue($row->relationLoaded('reviewer'));
        }
        self::assertLessThanOrEqual(6, count(DB::getQueryLog()));
        DB::disableQueryLog();
    }

    /** @return array{User, User, ProjectSubmission} */
    private function records(): array
    {
        $moderator = $this->dashboardUser('moderator', 'reviewer@example.test', 'مراجع المحتوى');
        $student = $this->dashboardUser('client', 'private.student@example.test', 'اسم طالب خاص');

        $course = new Course;
        $course->forceFill([
            'tenant_id' => 1,
            'name_ar' => 'كورس الاختبار',
            'is_coming_soon' => false,
            'is_catalog_visible' => true,
            'authoring_version' => 1,
        ])->save();
        $project = Project::query()->create([
            'requirements_text' => 'نفذ المشروع',
            'ai_prompt' => 'قيّم النتيجة',
            'passing_score' => 50,
        ]);
        $module = CourseModule::query()->create([
            'course_id' => $course->id,
            'title_ar' => 'الوحدة الأولى',
            'order' => 1,
        ]);
        CourseSection::query()->create([
            'course_id' => $course->id,
            'module_id' => $module->id,
            'title' => 'المشروع',
            'section_type' => 'project',
            'sectionable_type' => Project::class,
            'sectionable_id' => $project->id,
            'order' => 1,
        ]);
        $submission = ProjectSubmission::query()->create([
            'public_id' => (string) Str::uuid(),
            'user_id' => $student->id,
            'project_id' => $project->id,
            'idempotency_key' => 'privacy-contract',
            'submission_text' => 'ناتج المشروع',
            'effort_status' => ProjectSubmission::EFFORT_VALID,
            'review_status' => ProjectSubmission::STATUS_PENDING,
            'submitted_at' => now(),
        ]);

        return [$moderator, $student, $submission];
    }

    private function dashboardUser(string $role, string $email, string $name): User
    {
        $user = new User;
        $user->forceFill([
            'name_ar' => $name,
            'email' => $email,
            'role' => $role,
            'active' => true,

        ])->save();

        return $user;
    }

    public function test_review_list_and_details_show_the_current_name_after_profile_aliases_are_cleared(): void
    {
        [, $student, $submission] = $this->records();
        $student->forceFill(['name' => 'اسم الطالب الحالي', 'name_ar' => null, 'name_en' => null])->save();
        $admin = $this->dashboardUser('admin', 'display.owner@example.test', 'مالك ركن');
        $this->actingAs($admin, 'web');
        Filament::setCurrentPanel(Filament::getPanel('operations'));
        $reader = app(AdminProjectSubmissionReviewReadService::class);

        $listed = $reader->query([], true)->sole();
        self::assertSame('اسم الطالب الحالي', $listed->user->name);
        self::assertSame('اسم الطالب الحالي', $reader->show($submission, true)['submission']->user->name);
        Livewire::test(ListProjectSubmissions::class)
            ->assertTableColumnStateSet('student', 'اسم الطالب الحالي', $submission);
        Livewire::test(ViewProjectSubmission::class, ['record' => $submission->public_id])
            ->assertSee('اسم الطالب الحالي');

        $hidden = $reader->show($submission, false)['submission']->user;
        self::assertSame(['id'], array_keys($hidden->getAttributes()));
    }

    public function test_review_search_matches_the_current_name_without_exposing_it_to_moderators(): void
    {
        [, $student, $submission] = $this->records();
        $student->forceFill(['name' => 'اسم_50% مميز', 'name_ar' => null, 'name_en' => null])->save();
        $reader = app(AdminProjectSubmissionReviewReadService::class);
        self::assertSame([$submission->id], $reader->query(['search' => 'اسم_50%'], true)->pluck('id')->all());
        self::assertFalse($reader->query(['search' => 'اسم_50%'], false)->exists());
        self::assertFalse($reader->query(['search' => 'اسم_500'], true)->exists());
    }
}
