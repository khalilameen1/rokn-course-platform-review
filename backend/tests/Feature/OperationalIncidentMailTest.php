<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\InternalSignal;
use App\Models\OperationalIncident;
use App\Models\User;
use App\Services\OperationalIncidentMonitor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

final class OperationalIncidentMailTest extends TestCase
{
    use RefreshDatabase;

    public function test_backlog_resolves_only_after_the_queue_can_be_measured_again(): void
    {
        config(['queue.default' => 'database', 'operations.queue_backlog_limits.operations' => 1]);
        $manager = Queue::getFacadeRoot();
        $queue = $manager->connection('database');
        $queue->pushRaw('{}', 'operations');
        $queue->pushRaw('{}', 'operations');
        $monitor = app(OperationalIncidentMonitor::class);
        $monitor->reconcileIncidents();
        $incident = OperationalIncident::where('code', 'queue.operations.backlog')->firstOrFail();
        self::assertSame(OperationalIncident::STATUS_OPEN, $incident->status);

        Queue::shouldReceive('connection')->andThrow(new \RuntimeException('Queue unavailable'));
        $monitor->reconcileIncidents();
        self::assertSame(OperationalIncident::STATUS_OPEN, $incident->fresh()->status);
        self::assertSame(2, $queue->size('operations'));
        Queue::swap($manager);
        $queue->clear('operations');
        $monitor->reconcileIncidents();
        self::assertSame(OperationalIncident::STATUS_RESOLVED, $incident->fresh()->status);
    }

    public function test_monitor_retries_the_failed_recipient_without_a_worker_or_resending_to_the_other_admin(): void
    {
        config([
            'mail.default' => 'array',
            'mail.from.address' => 'monitor@example.test',
            'queue.default' => 'database',
            'operations.queue_heartbeat_required_queues' => ['operations'],
        ]);
        Cache::put(config('operations.scheduler_heartbeat_key'), now()->toIso8601String(), 600);
        $failed = User::query()->forceCreate([
            'name' => 'On-call admin', 'email' => 'first@example.test', 'role' => 'admin', 'active' => true,
        ]);
        $other = User::query()->forceCreate([
            'name' => 'Second admin', 'email' => 'second@example.test', 'role' => 'admin', 'active' => true,
        ]);
        User::query()->forceCreate([
            'name' => 'Learner', 'email' => 'learner@example.test', 'role' => 'client', 'active' => true,
        ]);

        $smtpFailure = true;
        $delivered = [];
        Event::listen(MessageSending::class, static function (MessageSending $event) use ($failed, &$smtpFailure): void {
            if ($smtpFailure && $event->message->getTo()[0]->getAddress() === $failed->email) {
                throw new TransportException('Test transport unavailable for this recipient');
            }
        });
        Event::listen(MessageSent::class, static function (MessageSent $event) use (&$delivered): void {
            $delivered[] = $event->sent->getEnvelope()->getRecipients()[0]->getAddress();
        });

        $this->artisan('ops:monitor-runtime')->assertSuccessful();
        self::assertSame([$other->email], $delivered);
        $pending = InternalSignal::query()->where('type', InternalSignal::OPERATIONAL_ALERT_EMAIL)
            ->where('status', InternalSignal::STATUS_PENDING)->sole();
        self::assertSame($failed->id, $pending->payload['admin_id']);
        $this->assertDatabaseHas('operational_incidents', [
            'code' => 'queue.operations.stale', 'status' => OperationalIncident::STATUS_OPEN,
        ]);

        $this->travel(1)->minute();
        $this->artisan('internal-signals:maintain')->assertSuccessful();
        $this->assertDatabaseCount('jobs', 0);
        $smtpFailure = false;
        $this->artisan('ops:monitor-runtime')->assertSuccessful();
        $this->artisan('ops:monitor-runtime')->assertSuccessful();

        self::assertSame([$other->email, $failed->email], $delivered);
        self::assertSame(2, $pending->fresh()->attempts);
        self::assertSame(InternalSignal::STATUS_HANDLED, $pending->fresh()->status);
        $this->assertDatabaseCount('jobs', 0);
    }
}
