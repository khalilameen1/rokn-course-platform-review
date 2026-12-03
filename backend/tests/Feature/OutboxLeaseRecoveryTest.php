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
