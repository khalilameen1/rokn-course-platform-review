<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Auth\EditStaffProfile;
use App\Filament\Pages\AppSettings;
use App\Filament\Pages\ArtworkSettings;
use App\Filament\Pages\PublicContent;
use App\Filament\Resources\AuditLogResource;
use App\Filament\Resources\AuditLogResource\Pages\ListAuditLogs;
use App\Filament\Resources\AuditLogResource\Pages\ViewAuditLog;
use App\Filament\Resources\CourseCodeResource;
use App\Filament\Resources\ModeratorResource;
use App\Filament\Resources\PackageResource;
use App\Filament\Resources\StudentResource;
use App\Http\Middleware\AuditAdminMutation;
use App\Http\Middleware\RequireAdminMfa;
use App\Models\AdminAuditLog;
use App\Models\Course;
use App\Models\CourseCode;
use App\Models\Package;
use App\Models\Path;
use App\Models\ProductFeatureFlag;
use App\Models\Setting;
use App\Models\StaffRole;
use App\Models\User;
use App\Services\AdminAuditLogReadService;
use App\Services\ProductSchemaReadiness;
use App\Services\StaffRoleService;
use App\Support\AdminAuditChangeRecorder;
use App\Support\BusinessClock;
use BezhanSalleh\FilamentShield\Resources\Roles\RoleResource;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification as MailNotification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\Support\ProductionCourseCodeSchema;
use Tests\TestCase;

final class AdminAuditLogPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(RequireAdminMfa::class);
    }

    public function test_admin_reads_and_filters_the_audit_trail(): void
    {
        $admin = $this->staff('admin', 'Owner Person');
        $moderator = $this->staff('moderator', 'Content Person');
        $old = $this->entry($admin, 'admin.coupons.update', now()->subDays(3));
        $today = $this->entry($moderator, 'admin.courses.update', now());
        $this->actingAs($admin);
        Filament::setCurrentPanel(Filament::getPanel('operations'));

        $this->get(route('admin.audit-log.index'))->assertRedirect(AuditLogResource::getUrl('index', ['filters' => ['criteria' => []]]));
        Livewire::test(ListAuditLogs::class)->assertCanSeeTableRecords([$old, $today]);
        Livewire::test(ListAuditLogs::class)->filterTable('criteria', ['actor_id' => $moderator->id])->assertCanSeeTableRecords([$today])->assertCanNotSeeTableRecords([$old]);
        Livewire::test(ListAuditLogs::class)->filterTable('criteria', ['action' => 'admin.coupons'])->assertCanSeeTableRecords([$old])->assertCanNotSeeTableRecords([$today]);
        Livewire::test(ListAuditLogs::class)->filterTable('criteria', ['from' => BusinessClock::now()->subDay()->format('Y-m-d')])->assertCanSeeTableRecords([$today])->assertCanNotSeeTableRecords([$old]);
        Livewire::test(ListAuditLogs::class)->filterTable('criteria', ['to' => BusinessClock::now()->subDay()->format('Y-m-d')])->assertCanSeeTableRecords([$old])->assertCanNotSeeTableRecords([$today]);
        Livewire::test(ListAuditLogs::class)->set('tableDeferredFilters.criteria', ['from' => '2026-10-10', 'to' => '2026-10-01'])->call('applyTableFilters')->assertHasErrors(['tableDeferredFilters.criteria.to']);
        $this->get(route('admin.audit-log.index', ['from' => '2026-10-10', 'to' => '2026-10-01']))->assertSessionHasErrors('to');
        $orderActivity = activity('lunar')->log('order settlement');
        $this->get(AuditLogResource::getUrl('view', ['record' => $orderActivity->getKey()]))->assertNotFound();
        self::assertSame(2, AdminAuditLog::query()->count());
        self::assertFalse(AuditLogResource::canCreate());
        self::assertFalse(AuditLogResource::canDelete($old));
    }

    public function test_the_activity_description_treats_request_paths_as_literal_urls(): void
    {
        $actor = $this->staff('admin', 'Operator');
        AdminAuditLog::record($actor, 'admin.test', 'dashboard/:causer.name', []);
        self::assertSame('dashboard/%3Acauser.name', AdminAuditLog::query()->sole()->description);
    }

    public function test_historical_actor_stays_filterable_with_the_current_display_name_and_recorded_role(): void
    {
        $admin = $this->staff('admin', 'Owner Person');
        $actor = $this->staff('moderator', 'Previous Name');
        $entry = $this->entry($actor, 'admin.courses.update', now());
        $actor->forceFill([
            'role' => 'client',
            'name' => '',
            'name_ar' => null,
            'name_en' => 'Current Display Name',
        ])->save();

        $this->actingAs($admin);
        Filament::setCurrentPanel(Filament::getPanel('operations'));
        Livewire::test(ListAuditLogs::class)
            ->filterTable('criteria', ['actor_id' => $actor->id])
            ->assertCanSeeTableRecords([$entry])
            ->assertSee('Current Display Name');
        $this->get(AuditLogResource::getUrl('view', ['record' => $entry]))
            ->assertOk()
            ->assertSee('Current Display Name');
        self::assertSame([$actor->id => 'Current Display Name'], app(AdminAuditLogReadService::class)->actors()->pluck('name', 'id')->all());
        self::assertSame('moderator', $entry->fresh()->getExtraProperty('actor_role'));
    }

    public function test_staff_history_round_trips_without_copying_order_activity_or_changing_the_actor(): void
    {
        $admin = $this->staff('admin', 'Operator');
        $audit = $this->entry($admin, 'admin.orders.show', now());
        $order = activity('lunar')->log('order activity');
        $files = app(ProductSchemaReadiness::class)->releaseMigrationFiles();
        $migration = require $files['2026_12_08_000002_move_staff_audit_to_activity_log'];
        $migration->down();
        $old = DB::table('admin_audit_logs')->sole();
        self::assertSame('admin.orders.show', $old->route_name);
        self::assertSame($audit->getExtraProperty('request_id'), $old->request_id);
        $migration->up();
        $restored = AdminAuditLog::query()->sole();
        self::assertSame($admin->getKey(), $restored->causer_id);
        self::assertSame($audit->getExtraProperty('request_fields'), $restored->getExtraProperty('request_fields'));
        self::assertSame($audit->created_at->timestamp, $restored->created_at->timestamp);
        self::assertSame($old->id, $restored->getExtraProperty('original_audit_id'));
        self::assertTrue($order->fresh()->exists);
        self::assertFalse(Schema::hasTable('admin_audit_logs'));
    }

    public function test_moderators_cannot_read_the_audit_trail_and_page_has_no_mutations(): void
    {
        $this->actingAs($this->staff('moderator', 'Content Person'))
            ->get(route('admin.audit-log.index'))->assertForbidden();
        $routes = collect(app('router')->getRoutes()->getRoutes())
            ->filter(fn ($route) => str_starts_with((string) $route->getName(), 'admin.audit-log.'));
        self::assertSame(['admin.audit-log.index'], $routes->map->getName()->values()->all());
        self::assertSame(['GET', 'HEAD'], $routes->first()->methods());
        Filament::setCurrentPanel(Filament::getPanel('operations'));
        Livewire::test(ListAuditLogs::class)->assertForbidden();
    }

    public function test_native_dates_use_cairo_days_and_search_wildcards_are_literal(): void
    {
        $admin = $this->staff('admin', 'Owner');
        $old = $this->entry($admin, 'admin.test_100%', BusinessClock::localInputToUtc('2026-10-18T23:59'));
        $current = $this->entry($admin, 'admin.test_100x', BusinessClock::localInputToUtc('2026-10-19T00:01'));
        $this->actingAs($admin);
        Filament::setCurrentPanel(Filament::getPanel('operations'));
        Livewire::test(ListAuditLogs::class)->filterTable('criteria', ['from' => '2026-10-19', 'to' => '2026-10-19'])
            ->assertCanSeeTableRecords([$current])->assertCanNotSeeTableRecords([$old]);
        Livewire::test(ListAuditLogs::class)->filterTable('criteria', ['action' => '100%'])
            ->assertCanNotSeeTableRecords([$current, $old]);
        Livewire::test(ListAuditLogs::class)->filterTable('criteria', ['action' => 'admin.test_100%'])
            ->assertCanSeeTableRecords([$old])->assertCanNotSeeTableRecords([$current]);
    }

    public function test_native_change_detail_escapes_text_and_preserves_array_values(): void
    {
        $admin = $this->staff('admin', 'Owner');
        $entry = $this->entry($admin, 'admin.test.update', now());
        $entry->update(['properties->changes' => [['subject' => 'User', 'id' => '1', 'event' => 'updated',
            'old' => ['label' => '<script>alert(1)</script>', 'options' => ['enabled' => true]],
            'attributes' => ['label' => 'الأحدث', 'options' => ['enabled' => false]],
        ]]]);
        $this->actingAs($admin);
        Filament::setCurrentPanel(Filament::getPanel('operations'));
        Livewire::test(ViewAuditLog::class, ['record' => $entry->id])->assertSee('الأحدث')
            ->assertSee('<script>alert(1)</script>')->assertDontSee('<script>alert(1)</script>', false);
        self::assertSame('{"enabled":true}', AuditLogResource::diff($entry)[0]['fields'][1]['before']);
        self::assertFalse(AuditLogResource::canEdit($entry));
    }

    public function test_mutation_records_before_and_after_for_allow_listed_fields_only(): void
    {
        $admin = $this->staff('admin', 'Owner Person');
        $student = User::query()->forceCreate([
            'name' => 'Learner', 'email' => Str::uuid().'@rokn.test', 'role' => 'client', 'active' => true,
            'password' => bcrypt('a-secret-password'),
        ]);

        $this->actingAs($admin);
        Filament::setCurrentPanel(Filament::getPanel('operations'));
        $page = $this->get(StudentResource::getUrl('view', ['record' => $student->id]))->assertOk();
        $mounted = $this->staffLivewire($this->snapshot($page, 'accountVersion'), [], [
            ['method' => 'mountAction', 'params' => ['setActive']],
        ])->assertOk();
        $this->staffLivewire($mounted->json('components.0.snapshot'), [], [['method' => 'callMountedAction']])->assertOk();
        self::assertFalse((bool) $student->fresh()->active);

        $entry = AdminAuditLog::query()->get()->first(fn ($entry) => filled($entry->getExtraProperty('changes')));
        self::assertNotNull($entry);
        self::assertSame([[
            'subject' => 'User', 'id' => (string) $student->id, 'event' => 'updated',
            'old' => ['active' => true], 'attributes' => ['active' => false],
        ]], $entry->getExtraProperty('changes'));
        self::assertStringNotContainsString('password', json_encode($entry->getExtraProperty('changes')));

        $this->actingAs($admin);
        Filament::setCurrentPanel(Filament::getPanel('operations'));
        Livewire::test(ViewAuditLog::class, ['record' => $entry->id])->assertSee('active')->assertSee('نعم')->assertSee('لا');
    }

    public function test_feature_decisions_and_role_changes_record_committed_values_only(): void
    {
        $admin = $this->staff('admin', 'Owner');
        $staff = $this->staff('moderator', 'Editor');
        $role = StaffRole::findOrCreate('finance', 'web');
        $recorder = AdminAuditChangeRecorder::begin();
        try {
            ProductFeatureFlag::query()->create(['key' => 'checkout', 'enabled' => false, 'rollout_percentage' => 0, 'owner' => 'operator', 'reason' => 'maintenance']);
            app(StaffRoleService::class)->assign($admin, $staff->id, [$role->id]);
            app(StaffRoleService::class)->assign($admin, $staff->id, [$role->id]);
        } finally {
            $entries = $recorder->finish();
        }
        self::assertCount(2, $entries);
        self::assertSame(false, $entries[0]['attributes']['enabled']);
        self::assertSame('checkout', $entries[0]['attributes']['key']);
        self::assertSame(['role_ids' => [], 'role_names' => []], $entries[1]['old']);
        self::assertSame(['role_ids' => [$role->id], 'role_names' => ['finance']], $entries[1]['attributes']);
        self::assertSame($staff->id, $entries[1]['user_id']);
        AdminAuditLog::record($admin, AuditAdminMutation::LIVEWIRE_ROUTE, 'operations/livewire', ['changes' => [$entries[1]]]);
        $this->actingAs($admin, 'web');
        Filament::setCurrentPanel(Filament::getPanel('operations'));
        Livewire::test(ViewAuditLog::class, ['record' => AdminAuditLog::query()->sole()->id])
            ->assertSee('حساب فريق #'.$staff->id)->assertSee('أسماء الأدوار')->assertSee('finance');
    }

    public function test_channel_decision_reason_and_course_path_edits_have_independent_audit_entries(): void
    {
        $package = Package::query()->create(['name_ar' => 'باقة', 'name_en' => 'Pack', 'price' => 100, 'coins' => 100, 'apple_product_id' => 'paid.coins', 'apple_enabled' => true, 'direct_enabled' => true]);
        $flag = ProductFeatureFlag::query()->create(['key' => 'checkout', 'enabled' => false, 'rollout_percentage' => 0, 'owner' => 'operator', 'reason' => 'maintenance']);
        $path = Path::query()->create(['title_ar' => 'مسار', 'title_en' => 'Path']);
        $course = Course::query()->forceCreate(['tenant_id' => 1, 'name_ar' => 'تصميم', 'price' => 100]);
        $reason = str_repeat('س', 255);
        $recorder = AdminAuditChangeRecorder::begin();
        try {
            $package->update(['apple_enabled' => false]);
            $flag->update(['reason' => $reason]);
            $course->forceFill(['path_id' => $path->id])->save();
        } finally {
            $entries = $recorder->finish();
        }
        self::assertSame([['apple_enabled' => true], ['reason' => 'maintenance'], ['path_id' => null]], array_column($entries, 'old'));
        self::assertSame([['apple_enabled' => false], ['reason' => $reason], ['path_id' => $path->id]], array_column($entries, 'attributes'));
    }

    public function test_changing_only_the_device_policy_is_auditable(): void
    {
        $settings = Setting::query()->firstOrCreate([]);
        $settings->update(['device_login_policy' => 'single_device']);
        $recorder = AdminAuditChangeRecorder::begin();
        try {
            $settings->update(['device_login_policy' => 'multiple_devices']);
        } finally {
            $entries = $recorder->finish();
        }
        self::assertSame([['device_login_policy' => 'single_device']], array_column($entries, 'old'));
        self::assertSame([['device_login_policy' => 'multiple_devices']], array_column($entries, 'attributes'));
    }

    public function test_recorder_ignores_unlisted_fields_and_rolled_back_writes(): void
    {
        $package = Package::query()->create([
            'name_ar' => 'باقة', 'name_en' => 'Pack', 'price' => 100, 'coins' => 1000, 'is_active' => true,
        ]);

        $recorder = AdminAuditChangeRecorder::begin();
        try {
            DB::transaction(function () use ($package): void {
                $package->update(['price' => 150, 'coins' => 2000]);
                throw new \RuntimeException('stale');
            });
        } catch (\RuntimeException) {
        }
        $package->refresh()->update(['name_ar' => 'اسم جديد']);
        $package->update(['coins' => 1500]);
        $entries = $recorder->finish();

        self::assertCount(1, $entries);
        self::assertSame('Package', $entries[0]['subject']);
        self::assertSame(['coins' => 1000], $entries[0]['old']);
        self::assertSame(['coins' => 1500], $entries[0]['attributes']);

        // Nothing is captured once the request's recorder has finished.
        $package->update(['coins' => 1700]);
        self::assertCount(1, $recorder->finish());
    }

    public function test_filament_price_change_is_audited_on_the_real_livewire_update(): void
    {
        $admin = $this->staff('admin', 'Owner Person');
        $package = Package::query()->create([
            'name_ar' => 'باقة', 'name_en' => 'Pack', 'price' => 100, 'coins' => 1000,
            'is_active' => true, 'direct_enabled' => true, 'google_enabled' => false, 'apple_enabled' => false,
            'sort_order' => 100,
        ]);
        Filament::setCurrentPanel(Filament::getPanel('operations'));
        $page = $this->actingAs($admin, 'web')
            ->get(PackageResource::getUrl('edit', ['record' => $package->id]))->assertOk();
        $snapshot = $this->snapshot($page, 'editorVersion');

        $update = app('livewire')->getUpdateUri();
        $headers = ['X-Livewire' => 'true'];
        $this->postJson($update, ['components' => [[
            'snapshot' => $snapshot, 'updates' => [], 'calls' => [],
        ]]], $headers)->assertOk();
        self::assertSame(0, AdminAuditLog::query()->count());

        $this->postJson($update, ['components' => [[
            'snapshot' => $snapshot, 'updates' => ['data.price' => 130],
            'calls' => [['path' => '', 'method' => 'save', 'params' => []]],
        ]]], $headers)->assertOk();

        self::assertSame('130.00', $package->fresh()->price);
        $entry = AdminAuditLog::query()->where('event', AuditAdminMutation::LIVEWIRE_ROUTE)->sole();
        self::assertSame((int) $admin->id, (int) $entry->causer_id);
        self::assertSame([[
            'subject' => 'Package', 'id' => (string) $package->id, 'event' => 'updated',
            'old' => ['price' => '100.00'], 'attributes' => ['price' => '130.00'],
        ]], $entry->getExtraProperty('changes'));
    }

    public function test_shield_role_creation_permission_only_edit_and_deletion_are_audited(): void
    {
        $this->actingAs($this->staff('admin', 'Owner'), 'web');
        Filament::setCurrentPanel(Filament::getPanel('operations'));
        $this->staffLivewire($this->snapshot($this->get(RoleResource::getUrl('create'))->assertOk(), 'data'), [
            'data.name' => 'audit-role', 'data.custom_permissions_tab' => ['team.read'],
        ], [['method' => 'create']])->assertOk();
        $role = StaffRole::findByName('audit-role', 'web');
        $created = AdminAuditLog::query()->where('event', AuditAdminMutation::LIVEWIRE_ROUTE)->sole()->getExtraProperty('changes');
        self::assertSame('created', $created[0]['event']);
        self::assertSame(['team.read'], $created[1]['attributes']['permissions']);

        $url = RoleResource::getUrl('edit', ['record' => $role->id]);
        $this->staffLivewire($this->snapshot($this->get($url)->assertOk(), 'data'), [
            'data.custom_permissions_tab' => ['finance.read'],
        ], [['method' => 'save']])->assertOk();
        $changed = AdminAuditLog::query()->latest('id')->firstOrFail()->getExtraProperty('changes');
        self::assertSame(['team.read'], $changed[0]['old']['permissions']);
        self::assertSame(['finance.read'], $changed[0]['attributes']['permissions']);
        self::assertTrue($role->fresh()->hasPermissionTo('finance.read'));

        $this->staffLivewire($this->snapshot($this->get($url)->assertOk(), 'data'), [], [
            ['method' => 'mountAction', 'params' => ['delete']], ['method' => 'callMountedAction'],
        ])->assertOk();
        self::assertNull($role->fresh());
        $deleted = AdminAuditLog::query()->latest('id')->firstOrFail()->getExtraProperty('changes');
        self::assertSame('deleted', $deleted[0]['event']);
        self::assertSame('audit-role', $deleted[0]['old']['name']);
        self::assertSame(3, AdminAuditLog::query()->count());
    }

    public function test_filament_staff_credentials_mfa_and_email_requests_are_audited_without_private_values(): void
    {
        Queue::fake();
        MailNotification::fake();
        $admin = $this->staff('admin', 'Owner');
        $staff = $this->staff('moderator', 'Editor');
        $staff->forceFill(['name_ar' => 'مسؤول محتوى', 'two_factor_confirmed_at' => now(), 'two_factor_secret' => Crypt::encrypt('JBSWY3DPEHPK3PXP')])->save();
        $this->actingAs($admin, 'web');
        Filament::setCurrentPanel(Filament::getPanel('operations'));
        $url = ModeratorResource::getUrl('edit', ['record' => $staff->id]);

        $this->staffLivewire($this->snapshot($this->get($url)->assertOk(), 'editorVersion'), [
            'data.manage_credentials' => true, 'data.email' => 'replacement@rokn.test',
            'data.password' => 'Audit-fixture-password', 'data.password_confirmation' => 'Audit-fixture-password',
        ], [['method' => 'save']])->assertOk();
        $credentials = AdminAuditLog::query()->sole();
        self::assertSame(['email' => '[redacted]', 'password' => '[redacted]'], $credentials->getExtraProperty('changes')[0]['attributes']);
        self::assertSame('replacement@rokn.test', $staff->fresh()->email);

        $response = $this->staffLivewire($this->snapshot($this->get($url)->assertOk(), 'editorVersion'), [], [
            ['method' => 'mountAction', 'params' => ['resetMfa']],
        ])->assertOk();
        $this->staffLivewire($response->json('components.0.snapshot'), ['mountedActions.0.data.confirm_email' => $staff->fresh()->email], [
            ['method' => 'callMountedAction'],
        ])->assertOk();
        self::assertNull($staff->fresh()->two_factor_confirmed_at);
        $reset = AdminAuditLog::query()->latest('id')->firstOrFail();
        self::assertSame(['mfa_reset' => true], $reset->getExtraProperty('changes')[0]['attributes']);

        $this->flushSession();
        $this->actingAs($staff->fresh(), 'web');
        $profile = $this->get(EditStaffProfile::getUrl())->assertOk();
        $this->staffLivewire($this->snapshot($profile, 'data'), [
            'data.email' => 'pending@rokn.test', 'data.current_password' => 'Audit-fixture-password',
            'data.password' => 'Audit-new-fixture-password', 'data.passwordConfirmation' => 'Audit-new-fixture-password',
        ], [['method' => 'save']])->assertOk();
        $selfEdit = AdminAuditLog::query()->latest('id')->firstOrFail();
        self::assertSame($staff->id, $selfEdit->causer_id);
        self::assertSame([['password' => '[redacted]'], ['email_change_requested' => true]], array_column($selfEdit->getExtraProperty('changes'), 'attributes'));
        self::assertSame('replacement@rokn.test', $staff->fresh()->email);
        self::assertTrue(Hash::check('Audit-new-fixture-password', $staff->fresh()->password));
        self::assertSame(3, AdminAuditLog::query()->count());
        foreach ([$credentials, $reset, $selfEdit] as $entry) {
            $properties = json_encode($entry->properties, JSON_THROW_ON_ERROR);
            foreach (['replacement@rokn.test', 'pending@rokn.test', 'Audit-fixture-password', 'Audit-new-fixture-password',
                'JBSWY3DPEHPK3PXP', $staff->fresh()->password, 'remember_token', 'two_factor_recovery_codes'] as $privateValue) {
                self::assertStringNotContainsString($privateValue, $properties);
            }
        }
    }

    private function staffLivewire(string $snapshot, array $updates, array $calls): TestResponse
    {
        return $this->postJson(app('livewire')->getUpdateUri(), ['components' => [[
            'snapshot' => $snapshot, 'updates' => $updates,
            'calls' => array_map(fn (array $call): array => $call + ['path' => '', 'params' => []], $calls),
        ]]], ['X-Livewire' => 'true']);
    }

    public function test_filament_audits_one_grant_without_a_legacy_batch_or_domain(): void
    {
        ProductionCourseCodeSchema::applySqliteBridge();
        $admin = $this->staff('admin', 'Owner Person');
        $legacyCourseFields = Schema::hasColumn('courses', 'tenant_id') ? ['tenant_id' => 1] : [];
        $course = Course::query()->forceCreate(['name_ar' => 'كورس المنحة', 'authoring_version' => 1] + $legacyCourseFields);
        Filament::setCurrentPanel(Filament::getPanel('operations'));
        $page = $this->actingAs($admin, 'web')->get(CourseCodeResource::getUrl('create'))->assertOk();
        $page->assertSee('الحد الأقصى للاستخدامات')->assertDontSee('عدد الأكواد')->assertDontSee('نطاقات البريد المسموح بها');
        $this->postJson(app('livewire')->getUpdateUri(), ['components' => [[
            'snapshot' => $this->snapshot($page, 'creationIntent'),
            'updates' => [
                'data.type' => 'course',
                'data.name' => 'كود المنحة',
                'data.course_id' => $course->id,
                'data.max_uses' => 10,
                'data.number_of_codes' => 100,
                'data.allowed_email_domains' => ['campus.edu'],
                'data.is_grant' => false,
            ],
            'calls' => [['path' => '', 'method' => 'create', 'params' => []]],
        ]]], ['X-Livewire' => 'true'])->assertOk();

        $issuedIds = CourseCode::query()->where('course_id', $course->id)->orderBy('id')->pluck('id')
            ->map(fn ($id): string => (string) $id)->all();
        self::assertCount(1, $issuedIds);
        self::assertNull(CourseCode::query()->findOrFail($issuedIds[0])->allowed_email_domains);
        $entry = AdminAuditLog::query()->where('event', AuditAdminMutation::LIVEWIRE_ROUTE)->sole();
        self::assertSame((int) $admin->id, (int) $entry->causer_id);
        self::assertSame($issuedIds, array_column($entry->getExtraProperty('changes'), 'id'));
        foreach ($entry->getExtraProperty('changes') as $change) {
            self::assertSame('CourseCode', $change['subject']);
            self::assertSame('created', $change['event']);
            self::assertTrue($change['attributes']['is_grant']);
            self::assertArrayNotHasKey('code', $change['attributes']);
        }
    }

    public function test_filament_audits_settings_and_published_content_without_copying_sensitive_values(): void
    {
        $admin = $this->staff('admin', 'Settings Editor');
        Filament::setCurrentPanel(Filament::getPanel('operations'));
        $this->actingAs($admin, 'web');
        $scenarios = [
            [AppSettings::class, ['data.bunny_enabled' => true, 'data.bunny_api_key' => 'example-audit-secret'], 'Setting', [
                'bunny_enabled' => true, 'bunny_api_key_secret' => '[redacted]',
            ]],
            [ArtworkSettings::class, ['data.slogan_1_ar' => 'example-artwork-copy'], 'DesignSetting', ['slogan_1_ar' => '[redacted]']],
            [PublicContent::class, ['data.policy_ar' => 'example-document-body'], 'About', ['policy_ar' => '[redacted]']],
        ];
        foreach ($scenarios as [$component, $updates, $subject, $expected]) {
            $snapshot = $this->snapshot($this->get($component::getUrl())->assertOk(), 'editorVersion');
            $this->postJson(app('livewire')->getUpdateUri(), ['components' => [[
                'snapshot' => $snapshot,
                'updates' => $updates,
                'calls' => [['path' => '', 'method' => 'save', 'params' => []]],
            ]]], ['X-Livewire' => 'true'])->assertOk();
            $entry = AdminAuditLog::query()->where('event', AuditAdminMutation::LIVEWIRE_ROUTE)->latest('id')->firstOrFail();
            self::assertSame((int) $admin->id, (int) $entry->causer_id);
            $change = collect($entry->getExtraProperty('changes'))->firstWhere('subject', $subject);
            self::assertNotNull($change);
            self::assertSame($expected, array_intersect_key($change['attributes'], $expected));
            foreach (['example-audit-secret', 'example-artwork-copy', 'example-document-body'] as $privateValue) {
                self::assertStringNotContainsString($privateValue, (string) json_encode($entry->properties));
            }
        }
        self::assertSame(3, AdminAuditLog::query()->where('event', AuditAdminMutation::LIVEWIRE_ROUTE)->count());
    }

    private function snapshot(TestResponse $page, string $stateKey): string
    {
        $document = new \DOMDocument;
        @$document->loadHTML('<?xml encoding="utf-8" ?>'.$page->getContent());
        foreach ((new \DOMXPath($document))->query('//*[@*[name() = "wire:snapshot"]]') as $element) {
            $candidate = $element->getAttribute('wire:snapshot');
            if (isset(json_decode($candidate, true, flags: JSON_THROW_ON_ERROR)['data'][$stateKey])) {
                return $candidate;
            }
        }

        self::fail('Livewire editor snapshot was not rendered.');
    }

    private function entry(User $actor, string $route, \DateTimeInterface $at): AdminAuditLog
    {
        activity(AdminAuditLog::LOG_NAME)->causedBy($actor)->event($route)->createdAt($at)
            ->withProperties(['request_id' => (string) Str::uuid(), 'actor_role' => $actor->role,
                'http_method' => 'PUT', 'route_parameters' => [], 'request_fields' => ['price'], 'response_status' => 302])
            ->log('dashboard/x');

        return AdminAuditLog::query()->latest('id')->firstOrFail();
    }

    private function staff(string $role, string $name): User
    {
        return User::query()->forceCreate([
            'name' => $name, 'email' => Str::uuid().'@rokn.test', 'role' => $role, 'active' => true,
        ]);
    }
}
