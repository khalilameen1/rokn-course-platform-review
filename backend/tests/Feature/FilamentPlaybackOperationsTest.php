<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Pages\PlaybackOperations;
use App\Http\Middleware\RequireAdminMfa;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\PlaybackSession;
use App\Models\StaffMember;
use App\Services\PlaybackMetricsService;
use App\Services\PlaybackOperationsService;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class FilamentPlaybackOperationsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(RequireAdminMfa::class);
        $this->actingAs(User::query()->forceCreate(['role' => 'admin', 'active' => true]), 'web');
        Filament::setCurrentPanel(Filament::getPanel('operations'));
    }

    public function test_native_monitor_keeps_privacy_safe_projection_and_ends_only_one_stale_session(): void
    {
        $stale = $this->playbackSession(true);
        $active = $this->playbackSession(false);
        $page = Livewire::test(PlaybackOperations::class)->assertOk()->assertCanSeeTableRecords([$stale->id, $active->id])
            ->assertDontSee('PRIVATE-DEVICE-OR-URL')->assertDontSee('PRIVATE-SENSITIVE-DIAGNOSTIC');
        $page->mountAction(TestAction::make('details')->table($stale->id))->assertSee('عالقة')->assertSee('لم يُرصد')->unmountAction();
        $page->callAction(TestAction::make('terminate')->table($stale->id))->assertNotified('تم إنهاء الجلسة العالقة وتسجيل العملية');
        self::assertSame('admin_stale_termination', $stale->fresh()->end_reason);
        self::assertNull($active->fresh()->ended_at);
        $this->actingAs(auth('web')->user(), 'api');
        $this->getJson('/api/v1/internal/playback/metrics?lesson_id='.$stale->lesson_id)
            ->assertOk()->assertJsonPath('data.active_sessions', 0);
        $this->getJson('/api/v1/internal/playback/metrics?lesson_id='.$active->lesson_id)
            ->assertOk()->assertJsonPath('data.active_sessions', 1);
    }

    public function test_dashboard_internal_metrics_and_maintenance_share_the_heartbeat_cutoff(): void
    {
        $this->travelTo(now()->startOfSecond());
        config(['playback.stale_after_minutes' => 180]);
        $cutoff = now()->subMinutes(120);
        $stale = $this->playbackSession(true);
        $stale->update(['started_at' => $cutoff->copy()->subMinute(), 'last_heartbeat_at' => $cutoff]);
        $active = $this->playbackSession(false);
        $active->update(['started_at' => $cutoff->copy()->subMinute(), 'last_heartbeat_at' => $cutoff->copy()->addSecond()]);

        Livewire::test(PlaybackOperations::class)->assertSee('120 دقائق بلا نشاط');
        $snapshot = app(PlaybackOperationsService::class)->snapshot();
        self::assertSame(1, $snapshot['summary']['active']);
        self::assertSame(1, $snapshot['summary']['stale']);

        $this->actingAs(auth('web')->user(), 'api');
        $this->getJson('/api/v1/internal/playback/metrics')->assertOk()->assertJsonPath('data.active_sessions', 1);
        $this->artisan('playback:maintain', ['--limit' => 5])->expectsOutput('closed=1 rolled_up=1')->assertSuccessful();
        self::assertSame('stale_timeout', $stale->fresh()->end_reason);
        self::assertNull($active->fresh()->ended_at);
    }

    public function test_fresh_heartbeat_after_confirmation_prevents_termination(): void
    {
        $stale = $this->playbackSession(true);
        $page = Livewire::test(PlaybackOperations::class)->mountAction(TestAction::make('terminate')->table($stale->id));
        $stale->forceFill(['last_heartbeat_at' => now()])->save();
        $page->callMountedAction();
        self::assertNull($stale->fresh()->ended_at);
    }

    public function test_content_operator_cannot_open_the_native_monitor(): void
    {
        $this->actingAs(User::query()->forceCreate(['role' => 'moderator', 'active' => true]), 'web');
        $this->get(PlaybackOperations::getUrl())->assertForbidden();
    }

    public function test_unused_preloads_are_closed_but_excluded_from_the_monitor_and_rollups(): void
    {
        $watched = $this->playbackSession(true);
        $watched->forceFill(['last_error_code' => 'BUFFER_TIMEOUT'])->save();
        $preload = $this->playbackSession(true);
        $preload->forceFill(['last_heartbeat_at' => null, 'last_position_seconds' => 0])->save();
        $freshPreload = $this->playbackSession(false);
        $freshPreload->forceFill(['started_at' => now(), 'last_heartbeat_at' => null, 'last_position_seconds' => 0])->save();

        $snapshot = app(PlaybackOperationsService::class)->snapshot();
        self::assertSame(0, $snapshot['summary']['active']);
        self::assertSame(1, $snapshot['summary']['stale']);
        self::assertSame(1, $snapshot['summary']['sessions']);
        Livewire::test(PlaybackOperations::class)->assertSee('توقف التحميل المؤقت')
            ->assertCanNotSeeTableRecords([$preload->id, $freshPreload->id]);

        $metrics = app(PlaybackMetricsService::class);
        self::assertSame(2, $metrics->finalizeStaleSessions());
        self::assertSame(2, $metrics->rollupEndedSessions());
        self::assertSame(1, $metrics->summary()['overall']['sessions']);
        self::assertSame(0, $metrics->summary()['active_sessions']);
    }

    public function test_migrated_staff_can_read_playback_metrics_only_with_operations_permission(): void
    {
        foreach (['operations.read' => 200, 'content.read' => 403] as $permission => $status) {
            $reader = User::query()->forceCreate(['role' => 'moderator', 'active' => true]);
            $member = StaffMember::query()->create(['user_id' => $reader->id]);
            $member->givePermissionTo(Permission::findOrCreate($permission, 'web'));
            $this->actingAs($reader, 'api')->getJson('/api/v1/internal/playback/metrics')->assertStatus($status);
        }
    }

    private function playbackSession(bool $stale): PlaybackSession
    {
        $course = Course::query()->forceCreate(['tenant_id' => 1, 'name_ar' => 'كورس التشغيل', 'is_coming_soon' => true]);
        $lesson = Lesson::query()->create(['list_id' => $course->id, 'title_ar' => 'مقطع الجلسة']);

        return PlaybackSession::query()->create([
            'id' => (string) Str::uuid(), 'user_id' => auth('web')->id(), 'lesson_id' => $lesson->id,
            'started_at' => now()->subHour(), 'last_heartbeat_at' => $stale ? now()->subHour() : now(),
            'source_host' => 'PRIVATE-DEVICE-OR-URL', 'diagnostics' => ['private' => 'PRIVATE-SENSITIVE-DIAGNOSTIC'],
            'last_position_seconds' => 42, 'duration_seconds' => 75, 'effective_quality' => '720p',
        ]);
    }
}
