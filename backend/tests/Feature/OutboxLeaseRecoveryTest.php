<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\DeliverOutboxEvent;
use App\Models\OutboxEvent;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class OutboxLeaseRecoveryTest extends TestCase
{
    use RefreshDatabase;

    public function test_maintenance_recovers_only_claims_still_stale_at_update_time(): void
    {
        Bus::fake();
        $completed = $this->staleEvent();
        $abandoned = $this->staleEvent();
        $workerFinished = false;
        DB::listen(function (QueryExecuted $query) use ($completed, &$workerFinished): void {
            if ($workerFinished || ! str_starts_with(strtolower($query->sql), 'select')
                || ! str_contains($query->sql, 'outbox_events') || ! str_contains($query->sql, 'locked_at')) {
                return;
            }
            $workerFinished = true;
            $completed->update(['status' => OutboxEvent::STATUS_DELIVERED, 'delivered_at' => now(), 'locked_at' => null]);
        });

        $this->artisan('outbox:maintain')->assertSuccessful();

        self::assertTrue($workerFinished);
        self::assertSame(OutboxEvent::STATUS_DELIVERED, $completed->fresh()->status);
        self::assertSame(OutboxEvent::STATUS_PENDING, $abandoned->fresh()->status);
        Bus::assertDispatchedTimes(DeliverOutboxEvent::class, 1);
        Bus::assertDispatched(DeliverOutboxEvent::class, fn ($job) => $job->outboxEventId === $abandoned->id);
    }

    public function test_blocked_aggregate_does_not_starve_an_independent_ready_event(): void
    {
        Bus::fake();
        $event = fn (string $aggregate, string $status) => OutboxEvent::create([
            'event_key' => (string) Str::uuid(), 'topic' => 'course.updated', 'payload' => [],
            'aggregate_type' => 'course', 'aggregate_id' => $aggregate, 'status' => $status,
        ]);
        $event('1', OutboxEvent::STATUS_FAILED);
        $waiting = $event('1', OutboxEvent::STATUS_BLOCKED);
        $ready = $event('2', OutboxEvent::STATUS_BLOCKED);

        $this->artisan('outbox:maintain', ['--dispatch' => 1])->assertSuccessful();

        self::assertSame(OutboxEvent::STATUS_BLOCKED, $waiting->refresh()->status);
        Bus::assertDispatched(DeliverOutboxEvent::class, fn ($job) => $job->outboxEventId === $ready->id);
    }

    public function test_pruning_preserves_a_failed_event_requeued_after_candidate_selection(): void
    {
        Bus::fake();
        $event = $this->staleEvent();
        OutboxEvent::query()->whereKey($event->id)->update([
            'status' => OutboxEvent::STATUS_FAILED, 'updated_at' => now()->subYears(2),
        ]);
        $requeued = false;
        DB::listen(function (QueryExecuted $query) use ($event, &$requeued): void {
            if ($requeued || ! str_starts_with(strtolower($query->sql), 'select')
                || ! str_contains($query->sql, 'outbox_events') || ! str_contains($query->sql, 'delivered_at')) {
                return;
            }
            $requeued = true;
            $event->update(['status' => OutboxEvent::STATUS_PENDING]);
        });

        $this->artisan('outbox:maintain', ['--dispatch' => 0, '--prune' => 1])->assertSuccessful();

        self::assertTrue($requeued);
        self::assertSame(OutboxEvent::STATUS_PENDING, $event->fresh()?->status);
    }

    public function test_retention_does_not_silently_skip_a_failed_ordering_barrier(): void
    {
        Bus::fake();
        $event = $this->staleEvent();
        $event->update(['aggregate_type' => 'course', 'aggregate_id' => '4']);
        OutboxEvent::query()->whereKey($event->id)->update([
            'status' => OutboxEvent::STATUS_FAILED, 'updated_at' => now()->subYears(2),
        ]);
        $successor = $this->staleEvent();
        $successor->update(['aggregate_type' => 'course', 'aggregate_id' => '4', 'status' => OutboxEvent::STATUS_BLOCKED]);

        $this->artisan('outbox:maintain', ['--prune' => 5])->assertSuccessful();
        $this->artisan('outbox:maintain')->assertSuccessful();

        self::assertSame(OutboxEvent::STATUS_FAILED, $event->fresh()?->status);
        self::assertSame(OutboxEvent::STATUS_BLOCKED, $successor->refresh()->status);
        Bus::assertNotDispatched(DeliverOutboxEvent::class);
    }

    private function staleEvent(): OutboxEvent
    {
        return OutboxEvent::create([
            'event_key' => (string) Str::uuid(),
            'topic' => 'course.updated',
            'payload' => [],
            'status' => OutboxEvent::STATUS_PROCESSING,
            'locked_at' => now()->subDay(),
        ]);
    }
}
