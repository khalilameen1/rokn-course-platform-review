<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\SendPostHogJourneys;
use App\Models\ProductEvent;
use App\Models\User;
use App\Services\ProductAnalyticsService;
use App\Support\ReportPeriod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

final class ProductEventIdentityTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_retry_after_sign_in_keeps_the_actor_already_sent_to_posthog(): void
    {
        $this->freezeSecond();
        config(['services.posthog.host' => 'http://posthog.test', 'services.posthog.project_token' => 'test']);
        Http::preventStrayRequests();
        Http::fake(['posthog.test/batch/' => Http::sequence()
            ->push(['status' => 'Ok', 'quota_limited' => ['events']])
            ->push(['status' => 'Ok'])
            ->push(['status' => 'Ok'])]);
        $payload = $this->payload();
        $this->postJson('/api/v1/product-events', $payload)->assertAccepted();
        $guest = ProductEvent::query()->sole();
        $job = new SendPostHogJourneys;
        try {
            $job->handle();
            self::fail('The rejected delivery must stay pending.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('PostHog did not accept', $exception->getMessage());
        }

        $user = User::query()->forceCreate(['role' => 'user', 'active' => true]);
        $this->actingAs($user, 'api')->postJson('/api/v1/product-events', $payload)
            ->assertAccepted()->assertJson(['accepted_count' => 0, 'duplicate_count' => 1]);
        self::assertNull($guest->fresh()->user_id);
        self::assertSame($guest->actor_key, $guest->fresh()->actor_key);
        $job->handle();
        $this->postJson('/api/v1/product-events', $payload)->assertAccepted();
        $job->handle();
        Http::assertSentCount(2);
        [$first, $retry] = Http::recorded()->all();
        self::assertSame($first[0]->data(), $retry[0]->data());

        $newPayload = $this->payload();
        $this->postJson('/api/v1/product-events', $newPayload)->assertAccepted();
        $signedIn = ProductEvent::query()->where('event_id', $newPayload['event_id'])->sole();
        self::assertSame($user->id, $signedIn->user_id);
        self::assertNotSame($guest->actor_key, $signedIn->actor_key);
        $job->handle();
        Http::assertSentCount(3);
        $report = app(ProductAnalyticsService::class)->overview(period: ReportPeriod::fromKey('all'));
        self::assertSame(2, $report['cohorts']->sum('actors'));
        self::assertSame(2, collect($report['activity'])->firstWhere('event', 'course_opened')['total']);
        $sentActors = array_map(fn ($call) => $call[0]['batch'][0]['properties']['distinct_id'], Http::recorded()->all());
        self::assertSame([$guest->actor_key, $guest->actor_key, $signedIn->actor_key], $sentActors);
    }

    public function test_event_id_cannot_be_reused_by_another_session_or_account(): void
    {
        $owner = User::query()->forceCreate(['role' => 'user', 'active' => true]);
        $other = User::query()->forceCreate(['role' => 'user', 'active' => true]);
        $payload = $this->payload();
        $this->actingAs($owner, 'api')->postJson('/api/v1/product-events', $payload)->assertAccepted();
        $this->postJson('/api/v1/product-events', array_replace($payload, ['session_key' => (string) Str::uuid()]))
            ->assertConflict();
        $this->actingAs($other, 'api')->postJson('/api/v1/product-events', $payload)->assertConflict();
        $this->actingAs($owner, 'api')->postJson('/api/v1/product-events', $payload)
            ->assertAccepted()->assertJson(['accepted_count' => 0, 'duplicate_count' => 1]);
        self::assertSame($owner->id, ProductEvent::query()->sole()->user_id);
    }

    public function test_erased_identity_cannot_be_restored_by_a_replayed_event(): void
    {
        $payload = $this->payload();
        $this->postJson('/api/v1/product-events', $payload)->assertAccepted();
        $event = ProductEvent::query()->sole();
        $event->forceFill(['user_id' => null, 'actor_key' => null, 'session_key' => null])->save();
        $user = User::query()->forceCreate(['role' => 'user', 'active' => true]);
        $this->actingAs($user, 'api')->postJson('/api/v1/product-events', $payload)->assertConflict();
        self::assertNull($event->fresh()->actor_key);
        self::assertNull($event->fresh()->user_id);
    }

    private function payload(): array
    {
        return ['event_id' => (string) Str::uuid(), 'session_key' => (string) Str::uuid(),
            'event_name' => 'course_opened', 'source' => 'app', 'occurred_at' => now()->toIso8601String()];
    }
}
