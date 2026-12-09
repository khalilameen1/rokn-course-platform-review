<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Auth\AdminSessionIdentity;
use App\Filament\Pages\OperationalRecovery;
use App\Filament\Pages\ProductOperations;
use App\Filament\Resources\AuditLogResource;
use App\Http\Middleware\AuditAdminMutation;
use App\Http\Middleware\RequireAdminMfa;
use App\Models\AdminAuditLog;
use App\Models\InternalSignal;
use App\Models\OutboxEvent;
use App\Models\StaffMember;
use App\Models\User;
use App\Services\OperationalRuntimeService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class FilamentOperationalRecoveryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(RequireAdminMfa::class);
        Bus::fake();
        $this->actingAs(User::query()->forceCreate(['email' => 'recovery@rokn.test', 'role' => 'admin', 'active' => true]), 'web');
        Filament::setCurrentPanel(Filament::getPanel('operations'));
    }

    public function test_projection_is_bounded_read_only_and_does_not_expose_payloads(): void
    {
        $event = $this->event();
        $this->job();
        $records = app(OperationalRuntimeService::class)->recoveryRecords();
        self::assertCount(2, $records);
        self::assertStringNotContainsString('private-secret', json_encode($records, JSON_THROW_ON_ERROR));
        $this->get(OperationalRecovery::getUrl())->assertOk()->assertDontSee('private-secret');
        self::assertSame(OutboxEvent::STATUS_FAILED, $event->fresh()->status);
        Bus::assertNothingDispatched();
    }

    public function test_retry_preserves_event_identity_and_does_not_touch_other_failures(): void
    {
        $event = $this->event();
        $other = $this->event();
        Livewire::test(OperationalRecovery::class)->callTableAction('retry', 'event:'.$event->id, ['reason' => 'Provider recovered and verified'])
            ->assertHasNoActionErrors()->assertNotified('تم تسجيل إجراء الاستعادة');
        self::assertSame(OutboxEvent::STATUS_PENDING, $event->fresh()->status);
        self::assertSame(OutboxEvent::STATUS_FAILED, $other->fresh()->status);
        self::assertSame(2, OutboxEvent::query()->count());
    }

    public function test_livewire_recovery_writes_the_actor_subject_and_reason_to_the_staff_audit_log(): void
    {
        $replayed = $this->event();
        $skipped = $this->event();
        $job = $this->job();
        $actor = auth('web')->id();
        $lastEntry = null;

        foreach ([
            ['retry', 'event:'.$replayed->id, $replayed->id, 'OutboxEvent', 'retried', 'Provider has recovered'],
            ['skip', 'event:'.$skipped->id, $skipped->id, 'OutboxEvent', 'skipped', 'Owner confirmed obsolete event'],
            ['acknowledge', 'job:'.$job, $job, 'FailedJob', 'acknowledged', 'Resolved without replaying the job'],
        ] as [$action, $record, $id, $subject, $operation, $reason]) {
            $document = new \DOMDocument;
            @$document->loadHTML('<?xml encoding="utf-8" ?>'.$this->get(OperationalRecovery::getUrl())->assertOk()->getContent());
            $snapshot = null;
            foreach ((new \DOMXPath($document))->query('//*[@*[name() = "wire:snapshot"]]') as $element) {
                $candidate = $element->getAttribute('wire:snapshot');
                if (json_decode($candidate, true, flags: JSON_THROW_ON_ERROR)['memo']['name'] === OperationalRecovery::class) {
                    $snapshot = $candidate;
                    break;
                }
            }
            self::assertNotNull($snapshot);
            $mounted = $this->livewireUpdate($snapshot, 'mountAction', [$action, [], ['table' => true, 'recordKey' => $record]]);
            self::assertNotEmpty(json_decode($mounted, true, flags: JSON_THROW_ON_ERROR)['data']['mountedActions'][0]);
            $this->livewireUpdate($mounted, 'callMountedAction', updates: ['mountedActions.0.data.reason' => $reason]);
            self::assertSame(
                match ($action) {
                    'retry' => OutboxEvent::STATUS_PENDING, 'skip' => OutboxEvent::STATUS_SKIPPED, default => false
                },
                $subject === 'OutboxEvent' ? OutboxEvent::findOrFail($id)->status : DB::table('failed_jobs')->where('id', $id)->exists(),
                'Recovery action did not run: '.$action,
            );

            $entry = AdminAuditLog::query()->where('event', AuditAdminMutation::LIVEWIRE_ROUTE)->latest('id')->firstOrFail();
            self::assertSame((int) $actor, (int) $entry->causer_id);
            $changes = $entry->getExtraProperty('changes');
            self::assertCount(1, $changes);
            self::assertSame([$subject, (string) $id, $operation, $reason], [
                $changes[0]['subject'], $changes[0]['id'], $changes[0]['event'], $changes[0]['attributes']['reason'],
            ]);
            self::assertStringNotContainsString('private-secret', json_encode($entry->properties, JSON_THROW_ON_ERROR));
            $lastEntry = $entry;
        }
        self::assertSame(3, AdminAuditLog::query()->where('event', AuditAdminMutation::LIVEWIRE_ROUTE)->count());
        self::assertSame(OutboxEvent::STATUS_PENDING, $replayed->fresh()->status);
        self::assertSame(OutboxEvent::STATUS_SKIPPED, $skipped->fresh()->status);
        $this->assertDatabaseMissing('failed_jobs', ['id' => $job]);

        $reader = User::query()->forceCreate(['role' => 'moderator', 'active' => true]);
        StaffMember::query()->create(['user_id' => $reader->id])->givePermissionTo(Permission::findOrCreate('operations.read', 'web'));
        $this->actingAs($reader, 'web')->withSession([
            AdminSessionIdentity::SESSION_KEY => app(AdminSessionIdentity::class)->fingerprint($reader),
        ]);
        $this->get(AuditLogResource::getUrl('view', ['record' => $lastEntry]))
            ->assertOk()->assertSee('إغلاق المهمة دون إعادة')->assertSee('Resolved without replaying the job');
    }

    public function test_classic_recovery_uses_the_same_audit_record_without_a_duplicate(): void
    {
        $event = $this->event();
        $route = 'admin.product-operations.outbox.skip';
        $reason = 'Confirmed obsolete by the owner';
        $this->post(route($route, $event), ['reason' => $reason])->assertRedirect();

        $entry = AdminAuditLog::query()->sole();
        self::assertSame($route, $entry->event);
        self::assertSame((int) auth('web')->id(), (int) $entry->causer_id);
        self::assertSame($reason, $entry->getExtraProperty('changes.0.attributes.reason'));
        self::assertSame(OutboxEvent::STATUS_SKIPPED, $event->fresh()->status);
    }

    private function livewireUpdate(string $snapshot, string $method, array $params = [], array $updates = []): string
    {
        return $this->postJson(app('livewire')->getUpdateUri(), ['components' => [[
            'snapshot' => $snapshot, 'updates' => $updates,
            'calls' => [['path' => '', 'method' => $method, 'params' => $params]],
        ]]], ['X-Livewire' => 'true'])->assertOk()->json('components.0.snapshot');
    }

    public function test_recovery_displays_only_stale_signals_and_uses_the_same_count_on_the_operations_page(): void
    {
        $failed = InternalSignal::query()->create([
            'signal_key' => 'signal-failed', 'type' => 'fixture.failed', 'status' => InternalSignal::STATUS_FAILED,
            'attempts' => 12, 'payload' => ['data' => 'private-secret'], 'payload_fingerprint' => hash('sha256', 'failed'),
        ]);
        InternalSignal::query()->create([
            'signal_key' => 'signal-due', 'type' => 'fixture.overdue', 'status' => InternalSignal::STATUS_PENDING,
            'attempts' => 1, 'available_at' => now()->subMinutes(6), 'payload' => [], 'payload_fingerprint' => hash('sha256', 'due'),
        ])->forceFill(['created_at' => now()->subMinutes(10)])->save();
        InternalSignal::query()->create([
            'signal_key' => 'signal-future', 'type' => 'fixture.future', 'status' => InternalSignal::STATUS_PENDING,
            'attempts' => 1, 'available_at' => now()->addMinutes(6), 'payload' => [], 'payload_fingerprint' => hash('sha256', 'future'),
        ])->forceFill(['created_at' => now()->subMinutes(10)])->save();

        $records = app(OperationalRuntimeService::class)->recoveryRecords();
        self::assertCount(2, $records);
        self::assertArrayNotHasKey('payload', $records['signal:'.$failed->id]);
        Livewire::test(OperationalRecovery::class)->assertOk()
            ->assertSee('إشارة #'.$failed->id)->assertSee('fixture.failed')->assertSee('fixture.overdue')
            ->assertDontSee('fixture.future')->assertDontSee('private-secret')
            ->assertTableActionHidden('retry', 'signal:'.$failed->id);
        $this->get(ProductOperations::getUrl())->assertOk()->assertSee('إشارات داخلية متأخرة أو فاشلة');
        self::assertSame(2, app(OperationalRuntimeService::class)->snapshot()['internal_signals']['stale_internal']);
        Bus::assertNothingDispatched();
    }

    public function test_skip_and_acknowledge_are_separate_confirmed_actions(): void
    {
        $event = $this->event();
        $job = $this->job();
        $other = $this->job();
        Livewire::test(OperationalRecovery::class)->callTableAction('skip', 'event:'.$event->id, ['reason' => 'Obsolete event confirmed by owner'])
            ->assertHasNoActionErrors();
        self::assertSame(OutboxEvent::STATUS_SKIPPED, $event->fresh()->status);
        Livewire::test(OperationalRecovery::class)->callTableAction('acknowledge', 'job:'.$job, ['reason' => 'Issue resolved without job replay'])
            ->assertHasNoActionErrors();
        self::assertFalse(DB::table('failed_jobs')->where('id', $job)->exists());
        self::assertTrue(DB::table('failed_jobs')->where('id', $other)->exists());
        Bus::assertNothingDispatched();
    }

    public function test_reason_is_required_and_readers_cannot_recover(): void
    {
        $event = $this->event();
        Livewire::test(OperationalRecovery::class)->callTableAction('skip', 'event:'.$event->id, ['reason' => 'short'])
            ->assertHasActionErrors(['reason']);
        self::assertSame(OutboxEvent::STATUS_FAILED, $event->fresh()->status);
        $reader = User::query()->forceCreate(['role' => 'moderator', 'active' => true]);
        $member = StaffMember::query()->create(['user_id' => $reader->id]);
        $member->givePermissionTo(Permission::findOrCreate('operations.read', 'web'));
        $this->actingAs($reader, 'web');
        Livewire::test(OperationalRecovery::class)->assertOk()->assertTableActionHidden('retry', 'event:'.$event->id)
            ->assertTableActionHidden('skip', 'event:'.$event->id);
    }

    public function test_already_recovered_event_is_not_replayed_from_an_open_modal(): void
    {
        $event = $this->event();
        $page = Livewire::test(OperationalRecovery::class)->mountTableAction('retry', 'event:'.$event->id);
        $event->update(['status' => OutboxEvent::STATUS_DELIVERED]);
        $page->setTableActionData(['reason' => 'An older open recovery modal'])->callMountedTableAction();
        self::assertSame(OutboxEvent::STATUS_DELIVERED, $event->fresh()->status);
        Bus::assertNothingDispatched();
    }

    private function event(): OutboxEvent
    {
        return OutboxEvent::query()->create(['event_key' => (string) Str::uuid(), 'topic' => 'test.operational-recovery',
            'aggregate_type' => 'course', 'aggregate_id' => '1', 'payload' => ['secret' => 'private-secret'],
            'status' => OutboxEvent::STATUS_FAILED, 'attempts' => 3]);
    }

    private function job(): int
    {
        return DB::table('failed_jobs')->insertGetId(['connection' => 'database', 'queue' => 'default',
            'payload' => 'private-secret', 'exception' => 'private-secret', 'failed_at' => now()]);
    }
}
