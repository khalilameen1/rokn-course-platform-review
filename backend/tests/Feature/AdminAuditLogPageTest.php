<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\AuditLogResource;
use App\Filament\Resources\AuditLogResource\Pages\ListAuditLogs;
use App\Filament\Resources\AuditLogResource\Pages\ViewAuditLog;
use App\Filament\Resources\CourseCodeResource;
use App\Filament\Resources\PackageResource;
use App\Http\Middleware\AuditAdminMutation;
use App\Http\Middleware\RequireAdminMfa;
use App\Models\AdminAuditLog;
use App\Models\Course;
use App\Models\CourseCode;
use App\Models\Package;
use App\Models\Path;
use App\Models\ProductFeatureFlag;
use App\Models\StaffRole;
use App\Services\StaffRoleService;
use App\Models\User;
use App\Services\StudentAccountStateService;
use App\Support\AdminAuditChangeRecorder;
use App\Support\BusinessClock;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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
        self::assertSame(2, AdminAuditLog::query()->count());
        self::assertFalse(AuditLogResource::canCreate());
        self::assertFalse(AuditLogResource::canDelete($old));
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
        $entry->update(['changes' => [['subject' => 'User', 'id' => '1', 'event' => 'updated',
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
        $version = app(StudentAccountStateService::class)->editorVersion($student->refresh());

        $this->actingAs($admin)->patch(route('admin.users.deactive', $student), [
            'expected_active' => '1', 'state_version' => $version,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $entry = AdminAuditLog::query()->where('route_name', 'admin.users.deactive')->sole();
        self::assertSame([[
            'subject' => 'User', 'id' => (string) $student->id, 'event' => 'updated',
            'old' => ['active' => true], 'attributes' => ['active' => false],
        ]], $entry->changes);
        self::assertStringNotContainsString('password', json_encode($entry->changes));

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
        self::assertSame(['role_ids' => []], $entries[1]['old']);
        self::assertSame(['role_ids' => [$role->id]], $entries[1]['attributes']);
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
        $entry = AdminAuditLog::query()->where('route_name', AuditAdminMutation::LIVEWIRE_ROUTE)->sole();
        self::assertSame((int) $admin->id, (int) $entry->actor_id);
        self::assertSame([[
            'subject' => 'Package', 'id' => (string) $package->id, 'event' => 'updated',
            'old' => ['price' => '100.00'], 'attributes' => ['price' => '130.00'],
        ]], $entry->changes);
    }

    public function test_filament_audits_every_code_in_a_full_scholarship_batch(): void
    {
        ProductionCourseCodeSchema::applySqliteBridge();
        $admin = $this->staff('admin', 'Owner Person');
        $legacyCourseFields = Schema::hasColumn('courses', 'tenant_id') ? ['tenant_id' => 1] : [];
        $course = Course::query()->forceCreate(['name_ar' => 'كورس المنحة', 'authoring_version' => 1] + $legacyCourseFields);
        Filament::setCurrentPanel(Filament::getPanel('operations'));
        $page = $this->actingAs($admin, 'web')->get(CourseCodeResource::getUrl('create'))->assertOk();
        $this->postJson(app('livewire')->getUpdateUri(), ['components' => [[
            'snapshot' => $this->snapshot($page, 'creationIntent'),
            'updates' => [
                'data.type' => 'course',
                'data.name' => 'دفعة المنحة',
                'data.course_id' => $course->id,
                'data.max_uses' => 10,
                'data.number_of_codes' => 100,
                'data.is_grant' => true,
            ],
            'calls' => [['path' => '', 'method' => 'create', 'params' => []]],
        ]]], ['X-Livewire' => 'true'])->assertOk();

        $issuedIds = CourseCode::query()->where('course_id', $course->id)->orderBy('id')->pluck('id')
            ->map(fn ($id): string => (string) $id)->all();
        self::assertCount(100, $issuedIds);
        $entry = AdminAuditLog::query()->where('route_name', AuditAdminMutation::LIVEWIRE_ROUTE)->sole();
        self::assertSame((int) $admin->id, (int) $entry->actor_id);
        self::assertSame($issuedIds, array_column($entry->changes, 'id'));
        foreach ($entry->changes as $change) {
            self::assertSame('CourseCode', $change['subject']);
            self::assertSame('created', $change['event']);
            self::assertTrue($change['attributes']['is_grant']);
            self::assertArrayNotHasKey('code', $change['attributes']);
        }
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
        return AdminAuditLog::query()->create([
            'request_id' => (string) Str::uuid(), 'actor_id' => $actor->id, 'actor_role' => $actor->role,
            'route_name' => $route, 'http_method' => 'PUT', 'path' => 'dashboard/x',
            'route_parameters' => [], 'request_fields' => ['price'], 'response_status' => 302, 'occurred_at' => $at,
        ]);
    }

    private function staff(string $role, string $name): User
    {
        return User::query()->forceCreate([
            'name' => $name, 'email' => Str::uuid().'@rokn.test', 'role' => $role, 'active' => true,
        ]);
    }
}
