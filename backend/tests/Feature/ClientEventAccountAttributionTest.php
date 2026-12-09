<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ClientEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

final class ClientEventAccountAttributionTest extends TestCase
{
    use RefreshDatabase;

    public function test_anonymous_delayed_reports_do_not_borrow_the_current_account_and_retries_keep_the_first_owner(): void
    {
        $first = User::query()->forceCreate(['role' => 'user', 'active' => true]);
        $second = User::query()->forceCreate(['role' => 'user', 'active' => true]);
        $payload = $this->payload();
        $this->actingAs($first, 'api')->withHeader('Authorization', 'Bearer test-first')
            ->postJson('/api/v1/client-events', $payload)->assertAccepted();
        self::assertSame($first->id, ClientEvent::query()->sole()->user_id);

        $this->actingAs($second, 'api')->withHeader('Authorization', 'Bearer test-second')
            ->postJson('/api/v1/client-events', $payload)->assertAccepted();
        self::assertSame($first->id, ClientEvent::query()->sole()->user_id);
        $anonymous = $this->payload();
        $this->withHeader('Authorization', '')->postJson('/api/v1/client-events', $anonymous)->assertAccepted();
        self::assertNull(ClientEvent::query()->where('client_event_id', $anonymous['client_event_id'])->sole()->user_id);
        $current = $this->payload();
        $this->withHeader('Authorization', 'Bearer test-second')->postJson('/api/v1/client-events', $current)->assertAccepted();
        self::assertSame($second->id, ClientEvent::query()->where('client_event_id', $current['client_event_id'])->sole()->user_id);
        $this->assertDatabaseCount('client_events', 3);
    }

    private function payload(): array
    {
        return ['client_event_id' => (string) Str::uuid(), 'event_name' => 'video_failure',
            'severity' => 'error', 'platform' => 'android', 'occurred_at' => now()->toIso8601String()];
    }
}
