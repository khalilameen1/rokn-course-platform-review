<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Auth\AdminSessionIdentity;
use App\Http\Middleware\RequireAdminMfa;
use App\Models\StaffMember;
use App\Models\StaffRole;
use App\Models\User;
use App\Services\StaffRoleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Laravel\Horizon\Contracts\HorizonCommandQueue;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\ProvisioningPlan;
use Laravel\Horizon\Supervisor;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class OperationsToolsAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_operational_tools_require_staff_and_mfa_even_on_local_environment(): void
    {
        $this->app->detectEnvironment(fn () => 'local');
        foreach (['/operations/queues', '/operations/health'] as $path) {
            $this->get($path)->assertRedirect(route('login'));
        }
        $admin = new User;
        $admin->forceFill(['email' => 'ops@example.test', 'role' => 'admin', 'active' => true])->save();
        $this->actingAs($admin, 'web');
        foreach (['/operations/queues', '/operations/health'] as $path) {
            $this->get($path)->assertRedirect(route('admin.mfa.setup'));
        }
        $this->withoutMiddleware(RequireAdminMfa::class);
        $this->get('/operations/health')->assertOk();
        self::assertTrue(Gate::forUser($admin)->allows('viewPulse'));
        $admin->forceFill(['role' => 'moderator'])->save();
        session()->forget(AdminSessionIdentity::SESSION_KEY);
        foreach (['/operations/queues', '/operations/health'] as $path) {
            $this->get($path)->assertForbidden();
        }
    }

    public function test_horizon_covers_each_current_queue_and_preserves_lease_headroom(): void
    {
        $supervisor = config('horizon.defaults.supervisor-1');
        self::assertEqualsCanonicalizing(config('operations.queue_heartbeat_required_queues'), $supervisor['queue']);
        self::assertGreaterThan(300, $supervisor['timeout']);
        self::assertLessThan(config('queue.connections.redis.retry_after'), $supervisor['timeout']);
    }

    public function test_horizon_allows_inspection_but_does_not_offer_a_server_side_replay_path(): void
    {
        $operator = User::query()->forceCreate(['role' => 'moderator', 'active' => true]);
        $member = StaffMember::query()->create(['user_id' => $operator->id]);
        $member->givePermissionTo(Permission::findOrCreate('operations.read', 'web'));
        $member->givePermissionTo(Permission::findOrCreate('operations.manage', 'web'));
        $this->withoutMiddleware(RequireAdminMfa::class)->actingAs($operator, 'web');
        $jobs = $this->mock(JobRepository::class);
        $jobs->shouldReceive('getFailed')->once()->andReturn(collect());
        $jobs->shouldReceive('countFailed')->once()->andReturn(0);

        $this->getJson(route('horizon.failed-jobs.index'))->assertOk()->assertJsonPath('jobs', []);
        foreach (['horizon.retry-jobs.show', 'horizon.jobs-batches.retry'] as $route) {
            $this->postJson(route($route, ['id' => 'recovery-fixture']))->assertForbidden();
        }
    }

    public function test_installed_horizon_accepts_the_plan_and_keeps_all_queues_in_one_bounded_pool(): void
    {
        $plan = ProvisioningPlan::get('configuration-contract');
        $this->mock(HorizonCommandQueue::class)->shouldReceive('flush')->twice();

        foreach (['production', 'local'] as $environment) {
            $options = $plan->optionsFor($environment, 'supervisor-1');
            self::assertNotNull($options);
            self::assertGreaterThanOrEqual(1, $options->minProcesses);
            self::assertGreaterThanOrEqual($options->minProcesses, $options->maxProcesses);
            self::assertFalse($options->balancing());

            // Native Horizon creates a pool per queue when balancing is on.
            // The current 1 GiB cluster has a total budget of two workers,
            // not a separate minimum worker for each of the seven queues.
            $supervisor = new Supervisor($options);
            self::assertCount(1, $supervisor->processPools);
            self::assertEqualsCanonicalizing(
                config('operations.queue_heartbeat_required_queues'),
                explode(',', $supervisor->processPools->first()->queue()),
            );
        }
    }

    public function test_status_distinguishes_recording_configuration_from_running_worker_evidence(): void
    {
        $owner = User::query()->forceCreate(['role' => 'admin', 'active' => true]);
        $this->withoutMiddleware(RequireAdminMfa::class)->actingAs($owner, 'web');
        foreach ([false, true] as $enabled) {
            config(['operations.horizon_enabled' => $enabled, 'pulse.enabled' => $enabled]);
            $this->get('/operations/system-status')->assertOk()
                ->assertSee($enabled ? 'حفظ مؤشرات الطوابير مفعّل' : 'حفظ مؤشرات الطوابير غير مفعّل')
                ->assertSee('حالة العامل الفعلية والمهام الجارية والفاشلة تظهر داخل Horizon')
                ->assertSee($enabled ? 'التسجيل مفعّل' : 'التسجيل غير مفعّل')
                ->assertSee(url('/operations/queues'), false)->assertSee(url('/operations/health'), false);
        }
    }

    public function test_operations_reader_can_open_pulse_but_cannot_manage_finance(): void
    {
        $owner = new User;
        $owner->forceFill(['role' => 'admin', 'active' => true])->save();
        $operator = new User;
        $operator->forceFill(['role' => 'admin', 'active' => true])->save();
        $roles = app(StaffRoleService::class);
        $roles->seedDefaults();
        $role = StaffRole::query()->create(['name' => 'operations_reader', 'guard_name' => 'web']);
        $role->givePermissionTo('operations.read');
        $roles->assign($owner, (int) $operator->id, [(int) $role->id]);
        $this->withoutMiddleware(RequireAdminMfa::class);
        $this->actingAs($operator, 'web')->get('/operations/health')->assertOk();
        $this->get('/operations/system-status')->assertOk()->assertSee('التسجيل غير مفعّل');
        $this->get('/operations/orders')->assertForbidden();
    }
}
