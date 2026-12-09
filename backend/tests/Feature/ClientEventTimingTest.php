<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ClientEvent;
use App\Models\ProductEvent;
use App\Models\User;
use App\Services\ProductEventService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

final class ClientEventTimingTest extends TestCase
{
    use RefreshDatabase;

    public function test_both_endpoints_use_the_delivery_age_and_clock_tolerance_contract(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-10T12:00:00Z'));
        config(['learner_contracts.client_event_timing.max_age_days' => 2,
            'learner_contracts.client_event_timing.max_future_skew_seconds' => 60]);
        foreach (['client-events', 'product-events'] as $endpoint) {
            $this->postJson('/api/v1/'.$endpoint, $this->payload($endpoint, now()->subDays(2)->subSecond()))
                ->assertUnprocessable()->assertJsonValidationErrors('occurred_at');
            foreach ([now()->subDays(2), now()->addSeconds(60), now()->addSeconds(61)] as $occurredAt) {
                $payload = $this->payload($endpoint, $occurredAt);
                $this->postJson('/api/v1/'.$endpoint, $payload)->assertAccepted();
                $stored = $endpoint === 'client-events'
                    ? ClientEvent::query()->where('client_event_id', $payload['client_event_id'])->sole()
                    : ProductEvent::query()->where('event_id', $payload['event_id'])->sole();
                $expected = $occurredAt->gt(now()->addSeconds(60)) ? now() : $occurredAt;
                self::assertTrue($stored->occurred_at->equalTo($expected), $endpoint.' '.$occurredAt);
            }
        }
    }

    public function test_committed_server_receipts_keep_their_original_time_beyond_the_client_window(): void
    {
        $this->freezeSecond();
        $occurredAt = now()->subDays(30);
        $user = User::query()->forceCreate(['role' => 'user', 'active' => true]);
        $event = app(ProductEventService::class)->record([
            'event_id' => (string) Str::uuid(), 'event_name' => 'purchase_completed',
            'source' => 'server', 'session_key' => null, 'occurred_at' => $occurredAt->toIso8601String(),
        ], $user);
        self::assertTrue($event->occurred_at->equalTo($occurredAt));
    }

    private function payload(string $endpoint, \DateTimeInterface $at): array
    {
        return ['occurred_at' => $at->format(DATE_ATOM)] + ($endpoint === 'client-events'
            ? ['client_event_id' => (string) Str::uuid(), 'event_name' => 'app_start', 'platform' => 'android']
            : ['event_id' => (string) Str::uuid(), 'session_key' => (string) Str::uuid(), 'event_name' => 'home_viewed']);
    }
}
