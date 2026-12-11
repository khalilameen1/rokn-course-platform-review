<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Auth\AdminPermissionMatrix;
use App\Auth\StaffAccess;
use App\Filament\Pages\ContentWorkspace;
use App\Filament\Pages\CourseCatalogue;
use App\Filament\Pages\PublicContent;

use App\Filament\Resources\OrderResource;
use App\Filament\Resources\StaffMemberResource;
use App\Filament\Resources\StaffMemberResource\Pages\ListStaffMembers;
use App\Filament\Widgets\TodayStats;
use App\Http\Middleware\RequireAdminMfa;
use App\Models\Course;
use App\Models\StaffMember;
use App\Models\StaffRole;
use App\Models\User;
use App\Services\StaffRoleService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

use Tests\TestCase;

final class StaffPermissionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_student_progress_requires_student_read_for_both_staff_routes(): void
    {
        $permissions = app(\App\Auth\StaffAccess::class);
        foreach (['admin.student-progress.index', 'admin.student-progress.show'] as $route) {
            self::assertSame('students.read', $permissions->routePermission($route, 'GET'));
        }
        self::assertSame('projects.read', $permissions->routePermission('admin.project-submissions.index', 'GET'));
        $owner = $this->user('owner');
        $reviewer = $this->user('reviewer');
        $reader = $this->user('reader');
        $roles = app(StaffRoleService::class);
        $roles->seedDefaults();
        $readerRole = StaffRole::findOrCreate('progress_reader', 'web');
        $readerRole->givePermissionTo('students.read');
        $roles->assign($owner, $reviewer->id, [(int) StaffRole::findByName('content_editor', 'web')->id]);
        $roles->assign($owner, $reader->id, [(int) $readerRole->id]);
        $this->withoutMiddleware(RequireAdminMfa::class);
        $this->actingAs($reviewer, 'web')->get('/operations/student-progress')->assertForbidden();
        $this->flushSession();
        $this->actingAs($reader, 'web')->get('/operations/student-progress')->assertOk();
    }

    public function test_a_stale_selection_cannot_overwrite_a_newer_assignment(): void
    {
        $owner = $this->user('owner');
        $operator = $this->user('operator', 'moderator');
        $roles = app(StaffRoleService::class);
        $roles->seedDefaults();
        $finance = (int) StaffRole::findByName('finance', 'web')->id;
        $editor = (int) StaffRole::findByName('content_editor', 'web')->id;
        $member = $roles->assign($owner, $operator->id, [$finance], []);
        try {
            $roles->assign($owner, $operator->id, [$editor], []);
            self::fail('Expected the stale assignment to be rejected.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('role_ids', $exception->errors());
        }
        self::assertEquals([$finance], $member->roles()->allRelatedIds()->all());
    }

    public function test_home_row_creation_and_editing_do_not_grant_deletion_to_a_content_editor(): void
    {
        $owner = $this->user('owner');
        $editor = $this->user('editor');
        $roles = app(StaffRoleService::class);
        $roles->seedDefaults();
        $roles->assign($owner, $editor->id, [(int) StaffRole::findByName('content_editor', 'web')->id]);
        $this->actingAs($editor, 'web');
        $row = new \App\Models\Classification;
        $resource = \App\Filament\Resources\ClassificationResource::class;
        self::assertTrue($resource::canCreate());
        self::assertTrue($resource::canEdit($row));
        self::assertFalse($resource::canDelete($row));
        self::assertFalse($resource::canDeleteAny());
        $this->actingAs($owner, 'web');
        self::assertTrue($resource::canDelete($row));
    }

    public function test_finance_only_role_restricts_even_a_legacy_administrator_in_both_dashboards(): void
    {
        $owner = $this->user('owner');
        $operator = $this->user('finance');
        $roles = app(StaffRoleService::class);
        $roles->seedDefaults();
        $roles->assign($owner, $operator->id, [(int) StaffRole::findByName('finance', 'web')->id]);
        $this->withoutMiddleware(RequireAdminMfa::class);
        $this->actingAs($operator, 'web');
        $this->get('/operations/orders')->assertOk();
        $this->get(route('admin.orders.index'))->assertRedirect(OrderResource::listUrl());
        $this->get('/operations/orders/report')->assertOk();
        $this->get('/operations/students')->assertForbidden();
        $this->get(route('admin.courses.index'))->assertForbidden();
        $this->get('/operations/health')->assertForbidden();
        self::assertFalse(TodayStats::canView());
        self::assertFalse(StaffMemberResource::canViewAny());
        $this->get(route('admin.dashboard'))->assertRedirect('/operations');
    }

    public function test_removing_content_access_after_opening_the_editor_preserves_the_published_text(): void
    {
        $owner = $this->user('owner');
        $editor = $this->user('editor');
        $roles = app(StaffRoleService::class);
        $roles->seedDefaults();
        $this->withoutMiddleware(RequireAdminMfa::class);
        $this->actingAs($editor, 'web');
        Filament::setCurrentPanel(Filament::getPanel('operations'));

        $page = Livewire::test(PublicContent::class);
        $page->fillForm(['about_ar' => 'النص المعتمد'])->call('save')->assertNotified('تم حفظ التغييرات');
        $page->set('data.about_ar', 'تعديل لم ينشر');
        $roles->assign($owner, $editor->id, [(int) StaffRole::findByName('finance', 'web')->id]);
        $page->call('save')->assertForbidden();

        $this->getJson('/api/v1/content/pages/about', ['locale' => 'ar'])
            ->assertOk()->assertJsonPath('data.managed_body', 'النص المعتمد');
        $this->get(PublicContent::getUrl())->assertForbidden();
        $this->get('/operations/orders')->assertOk();
    }


    public function test_customer_support_can_read_an_unlinked_case_without_financial_or_moderation_authority(): void
    {
        $owner = $this->user('owner');
        $reviewer = $this->user('reviewer', 'moderator');
        $roles = app(StaffRoleService::class);
        $roles->seedDefaults();
        $roles->assign($owner, $reviewer->id, [(int) StaffRole::findByName('customer_support', 'web')->id]);
        $matrix = app(AdminPermissionMatrix::class);
        self::assertTrue($matrix->allows($reviewer, 'admin.feedback.show', 'GET'));
        self::assertFalse($matrix->allows($reviewer, 'admin.feedback.message', 'POST'));
        self::assertFalse($matrix->allows($reviewer, 'admin.feedback.update', 'PATCH'));
        self::assertFalse($matrix->allows($reviewer, 'admin.orders.index', 'GET'));
        self::assertFalse($matrix->allowsCapability($reviewer, AdminPermissionMatrix::ACCOUNT_CREDENTIALS));
        $this->withoutMiddleware(RequireAdminMfa::class);
        $this->actingAs($reviewer, 'web')->get('/operations/shield/roles')->assertForbidden();
        $case = \App\Models\FeedbackReport::create([
            'public_id' => (string) \Illuminate\Support\Str::ulid(), 'user_id' => $this->user('learner', 'client')->id,
            'category' => 'bug', 'message' => 'دفعت والكورس لم يفتح', 'status' => 'new', 'priority' => 'normal',
        ]);
        Filament::setCurrentPanel(Filament::getPanel('operations'));
        Livewire::test(\App\Filament\Resources\FeedbackResource\Pages\ViewFeedback::class, ['record' => $case->id])
            ->assertSee($case->message)->assertActionHidden('reportConversation')
            ->assertActionHidden('state')->assertActionHidden('compensate');
        self::assertFalse($matrix->allows($reviewer, 'admin.feedback.compensate', 'POST'));
        self::assertFalse($matrix->allows($reviewer, 'admin.feedback.portfolio-sharing', 'POST'));
    }

    public function test_default_role_setup_is_repeatable_and_does_not_assign_or_expand_existing_accounts(): void
    {
        $editor = $this->user('editor', 'moderator');
        $roles = app(StaffRoleService::class);
        $roles->seedDefaults();
        $roles->seedDefaults();
        self::assertSame(4, StaffRole::query()->count());
        self::assertSame(0, StaffMember::query()->count());
        self::assertFalse(app(AdminPermissionMatrix::class)->allows($editor, 'admin.orders.index', 'GET'));
        self::assertFalse(app(AdminPermissionMatrix::class)->allows($editor, 'admin.teachers.destroy', 'DELETE'));
        self::assertTrue(app(AdminPermissionMatrix::class)->allows($editor, 'admin.teachers.index', 'GET'));
    }

    public function test_roles_cannot_be_attached_to_a_learner_or_self_downgraded(): void
    {
        $owner = $this->user('owner');
        $learner = $this->user('learner', 'client');
        $service = app(StaffRoleService::class);
        $service->seedDefaults();
        $finance = (int) StaffRole::findByName('finance', 'web')->id;
        foreach ([$learner->id, $owner->id] as $id) {
            try {
                $service->assign($owner, $id, [$finance]);
                self::fail('The invalid assignment was accepted');
            } catch (ValidationException $exception) {
                self::assertArrayHasKey('role_ids', $exception->errors());
            }
        }
        self::assertSame(0, StaffMember::query()->count());
    }

    public function test_shield_roles_and_assignment_screens_render_for_the_owner(): void
    {
        $owner = $this->user('owner');
        app(StaffRoleService::class)->seedDefaults();
        $this->withoutMiddleware(RequireAdminMfa::class);
        $this->actingAs($owner, 'web');
        Filament::setCurrentPanel(Filament::getPanel('operations'));
        foreach (['/operations/staff-members', '/operations/shield/roles', '/operations/shield/roles/create'] as $path) {
            $this->get($path)->assertOk();
        }
        self::assertFalse($owner->can('update', StaffRole::findByName('owner', 'web')));
        self::assertFalse($owner->can('delete', StaffRole::findByName('owner', 'web')));
    }

    public function test_self_assignment_preserves_effective_permissions_instead_of_requiring_a_role_name(): void
    {
        $owner = $this->user('owner');
        $roles = app(StaffRoleService::class);
        $keys = array_keys(StaffAccess::permissionLabels());
        $keys = array_map(fn (string $key) => Permission::findOrCreate($key, 'web'), $keys);
        $incomplete = StaffRole::findOrCreate('owner', 'web')->givePermissionTo('team.manage');
        $first = StaffRole::findOrCreate('lead', 'web')->givePermissionTo(array_slice($keys, 0, 10));
        $second = StaffRole::findOrCreate('operator', 'web')->givePermissionTo(array_slice($keys, 10));

        try {
            $roles->assign($owner, $owner->id, [$incomplete->id]);
            self::fail('The incomplete selection must not change the current administrator.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('role_ids', $exception->errors());
        }
        self::assertSame(0, StaffMember::query()->count());
        $member = $roles->assign($owner, $owner->id, [$first->id, $second->id]);
        self::assertTrue(app(AdminPermissionMatrix::class)->isAdministrator($owner));
        $member->givePermissionTo(array_slice($keys, 10));
        $roles->assign($owner, $owner->id, [$first->id], [$second->id, $first->id]);
        $this->withoutMiddleware(RequireAdminMfa::class);
        $this->actingAs($owner, 'web')->get(StaffMemberResource::getUrl())->assertOk();
        Filament::setCurrentPanel(Filament::getPanel('operations'));
        Livewire::test(ListStaffMembers::class)
            ->callAction(TestAction::make('assign')->table($member), ['role_ids' => [$incomplete->id]])
            ->assertNotified('لا يمكنك تقليل صلاحيات حسابك من جلسته الحالية');
        self::assertSame([$first->id], $member->fresh()->roles()->allRelatedIds()->all());
    }

    public function test_content_reader_cannot_open_write_forms_and_does_not_see_create_actions(): void
    {
        $tenant = Schema::hasColumn('courses', 'tenant_id') ? ['tenant_id' => 1] : [];
        $course = Course::query()->forceCreate(['name_ar' => 'كورس', 'authoring_version' => 1] + $tenant);
        $reader = $this->user('reader', 'moderator');
        $member = StaffMember::query()->create(['user_id' => $reader->id]);
        $member->givePermissionTo(Permission::findOrCreate('content.read', 'web'));
        $this->withoutMiddleware(RequireAdminMfa::class);
        $this->actingAs($reader, 'web');
        Filament::setCurrentPanel(Filament::getPanel('operations'));

        foreach ([ContentWorkspace::class, CourseCatalogue::class] as $page) {
            Livewire::test($page)->assertOk()->assertActionHidden('create');
        }
        $this->get(route('admin.courses.create'))->assertForbidden();
        $this->call('HEAD', route('admin.courses.create'))->assertForbidden();
        $this->get(route('admin.courses.edit', $course))->assertForbidden();
        $this->post(route('admin.courses.store'))->assertForbidden();

        $member->givePermissionTo(Permission::findOrCreate('content.manage', 'web'));
        foreach ([ContentWorkspace::class, CourseCatalogue::class] as $page) {
            Livewire::test($page)->assertActionVisible('create');
        }
        $this->get(route('admin.courses.create'))->assertOk();
        $this->get(route('admin.courses.edit', $course))->assertRedirect(route('admin.courses.show', $course));
    }

    private function user(string $name, string $role = 'admin'): User
    {
        $user = new User;
        $user->forceFill(['name_ar' => $name, 'email' => $name.'@staff.example.test', 'role' => $role, 'active' => true])->save();

        return $user;
    }
}
