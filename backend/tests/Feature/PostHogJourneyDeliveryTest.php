<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\SendPostHogJourneys;
use App\Models\ProductEvent;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

final class PostHogJourneyDeliveryTest extends TestCase
{
    public function test_only_confirmed_server_events_are_sent_and_a_retry_keeps_their_identity(): void
    {
        $this->artisan('migrate:fresh')->assertExitCode(0);
        config(['services.posthog.host' => 'http://posthog.test', 'services.posthog.project_token' => 'test']);
        Http::preventStrayRequests();
        Http::fake(['posthog.test/batch/' => Http::sequence()
            ->push(['status' => 'Ok', 'quota_limited' => ['events']])
            ->push(['status' => 'Ok'])]);

        $attributes = [
            'actor_key' => hash('sha256', 'example'),
            'event_name' => 'purchase_completed',
            'course_id' => 10,
            'occurred_at' => now()->subDays(5),
            'received_at' => now(),
        ];
        $paid = ProductEvent::create($attributes + ['event_id' => (string) Str::uuid(), 'source' => 'server']);
        ProductEvent::create($attributes + ['event_id' => (string) Str::uuid(), 'source' => 'app']);
        $job = new SendPostHogJourneys;
        try {
            $job->handle();
            self::fail('A quota rejection was marked as delivered.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('PostHog did not accept', $exception->getMessage());
        }
        self::assertNull($paid->fresh()->posthog_accepted_at);
        $job->handle();
        $job->handle();

        Http::assertSentCount(2);
        [$first, $retry] = Http::recorded()->all();
        self::assertSame($first[0]->data(), $retry[0]->data());
        self::assertTrue($first[0]['historical_migration']);
        self::assertCount(1, $first[0]['batch']);
        $entry = $first[0]['batch'][0];
        self::assertSame($paid->event_id, $entry['uuid']);
        self::assertSame($paid->actor_key, $entry['properties']['distinct_id']);
        self::assertSame($paid->occurred_at->toIso8601String(), $entry['timestamp']);
        self::assertNotNull($paid->fresh()->posthog_accepted_at);
    }
}
