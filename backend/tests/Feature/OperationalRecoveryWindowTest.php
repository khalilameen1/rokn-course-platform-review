<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\ProcessInternalSignal;
use App\Models\AccountFileDeletion;
use App\Models\InternalSignal;
use App\Services\InternalSignalService;
use App\Services\OperationalRuntimeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

final class OperationalRecoveryWindowTest extends TestCase
{
    use RefreshDatabase;

    public function test_deferred_work_is_only_overdue_after_its_due_time_and_grace_period(): void
    {
        $this->freezeTime();
        Queue::fake();
        $signal = app(InternalSignalService::class)->record('unknown.type', 'deferred', ['event_id' => 1]);
        $signal->update(['available_at' => now()->addHour()]);
        $runtime = app(OperationalRuntimeService::class);

        $this->travel(59)->minutes();
        self::assertSame(0, $runtime->snapshot()['internal_signals']['stale_internal']);
        $this->travel(5)->minutes();
        self::assertSame(0, $runtime->snapshot()['internal_signals']['stale_internal']);
        $this->travel(1)->minutes();
        self::assertSame(1, $runtime->snapshot()['internal_signals']['stale_internal']);
    }

    public function test_dashboard_and_recovery_agree_when_a_processing_lease_expires(): void
    {
        $this->freezeTime();
        Queue::fake();
        $signal = app(InternalSignalService::class)->record('unknown.type', 'leased', ['event_id' => 2]);
        $signal->update([
            'status' => InternalSignal::STATUS_PROCESSING,
            'locked_at' => now()->subSeconds(179),
            'dispatched_at' => now()->subSeconds(179),
        ]);
        Queue::fake();
        $runtime = app(OperationalRuntimeService::class);

        self::assertSame(0, $runtime->snapshot()['internal_signals']['stale_internal']);
        $this->artisan('internal-signals:maintain')->assertSuccessful();
        self::assertSame(InternalSignal::STATUS_PROCESSING, $signal->refresh()->status);
        Queue::assertNothingPushed();

        $this->travel(1)->seconds();
        self::assertSame(1, $runtime->snapshot()['internal_signals']['stale_internal']);
        $this->artisan('internal-signals:maintain')->assertSuccessful();
        self::assertSame(InternalSignal::STATUS_PENDING, $signal->refresh()->status);
        Queue::assertPushed(ProcessInternalSignal::class, 1);
    }

    public function test_file_cleanup_is_reported_as_failed_only_after_the_last_attempt(): void
    {
        config(['operations.account_file_cleanup_max_attempts' => 10]);
        $file = AccountFileDeletion::create([
            'disk' => 'local',
            'path_hash' => hash('sha256', 'file'),
            'path' => 'file',
            'status' => AccountFileDeletion::STATUS_FAILED,
            'attempts' => 9,
            'available_at' => now()->addHour(),
        ]);
        $runtime = app(OperationalRuntimeService::class);

        self::assertSame(0, $runtime->snapshot()['cleanup']['failed_files']);
        $file->update(['attempts' => 10]);
        self::assertSame(1, $runtime->snapshot()['cleanup']['failed_files']);
    }
}
