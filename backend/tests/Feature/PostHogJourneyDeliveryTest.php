<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\DeliverOutboxEvent;
use App\Jobs\SendPostHogJourneys;
use App\Models\OutboxEvent;
use App\Models\ProductEvent;
use App\Models\WebhookEndpoint;
use App\Services\OutboxService;
use App\Services\WebhookDestinationPolicy;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

final class PostHogJourneyDeliveryTest extends TestCase
{
    public function test_browsing_and_confirmed_transitions_are_sent_and_retries_keep_their_identity(): void
    {
        $this->artisan('migrate:fresh')->assertExitCode(0);
        config(['services.posthog.host' => 'http://posthog.test', 'services.posthog.project_token' => 'test']);
        Http::preventStrayRequests();
        Http::fake(['posthog.test/batch/' => Http::sequence()
            ->push(['status' => 'Ok'])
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
        $view = ProductEvent::create(array_replace($attributes, [
            'event_id' => (string) Str::uuid(), 'source' => 'app',
            'event_name' => 'course_opened', 'screen_key' => 'home', 'campaign_key' => 'winter',
        ]));
        $search = ProductEvent::create(array_replace($attributes, [
            'event_id' => (string) Str::uuid(), 'source' => 'app', 'event_name' => 'search_zero_results',
            'occurred_at' => now(), 'value' => 0, 'session_key' => hash('sha256', 'local-session'),
        ]));
        $job = new SendPostHogJourneys;
        try {
            $job->handle();
            self::fail('A quota rejection was marked as delivered.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('PostHog did not accept', $exception->getMessage());
        }
        self::assertNull($paid->fresh()->posthog_accepted_at);
        self::assertNotNull($search->fresh()->posthog_accepted_at);
        $job->handle();
        $job->handle();

        Http::assertSentCount(3);
        [$live, $first, $retry] = Http::recorded()->all();
        self::assertFalse($live[0]['historical_migration']);
        self::assertSame([$search->event_id], array_column($live[0]['batch'], 'uuid'));
        self::assertSame(0, $live[0]['batch'][0]['properties']['value']);
        self::assertArrayNotHasKey('session_key', $live[0]['batch'][0]['properties']);
        self::assertSame($first[0]->data(), $retry[0]->data());
        self::assertTrue($first[0]['historical_migration']);
        self::assertCount(2, $first[0]['batch']);
        self::assertSame($view->event_id, $first[0]['batch'][1]['uuid']);
        self::assertSame('winter', $first[0]['batch'][1]['properties']['campaign']);
        self::assertSame('home', $first[0]['batch'][1]['properties']['screen']);
        $entry = $first[0]['batch'][0];
        self::assertSame($paid->event_id, $entry['uuid']);
        self::assertSame($paid->actor_key, $entry['properties']['distinct_id']);
        self::assertSame($paid->occurred_at->toIso8601String(), $entry['timestamp']);
        self::assertNotNull($paid->fresh()->posthog_accepted_at);
    }

    public function test_export_keeps_only_search_lengths_inside_the_shared_limit(): void
    {
        $this->artisan('migrate:fresh')->assertExitCode(0);
        config(['services.posthog.host' => 'http://posthog.test', 'services.posthog.project_token' => 'test',
            'learner_contracts.product_events.search_length_max' => 4]);
        Http::preventStrayRequests();
        Http::fake(['posthog.test/batch/' => Http::response(['status' => 'Ok'])]);
        foreach ([0, 4, 5, -1, null] as $value) {
            ProductEvent::create([
                'event_id' => (string) Str::uuid(), 'actor_key' => hash('sha256', 'learner'),
                'source' => 'app', 'event_name' => 'search_zero_results', 'value' => $value,
                'occurred_at' => now(), 'received_at' => now(),
            ]);
        }
        (new SendPostHogJourneys)->handle();
        Http::assertSentCount(1);
        $batch = Http::recorded()->first()[0]['batch'];
        self::assertCount(5, $batch);
        self::assertSame(0, $batch[0]['properties']['value']);
        self::assertSame(4, $batch[1]['properties']['value']);
        foreach (array_slice($batch, 2) as $event) {
            self::assertArrayNotHasKey('value', $event['properties']);
        }
    }

    public function test_legacy_client_transition_does_not_leave_the_webhook_outbox(): void
    {
        $this->artisan('migrate:fresh')->assertExitCode(0);
        Queue::fake();
        Http::preventStrayRequests();
        Http::fake();
        WebhookEndpoint::query()->create([
            'name' => 'Receipts', 'url' => 'https://webhook.test', 'secret' => str_repeat('s', 32),
            'events' => ['*'], 'is_active' => true,
        ]);
        $legacy = app(OutboxService::class)->record('product.purchase_completed', ['source' => 'app']);

        (new DeliverOutboxEvent($legacy->id))->handle(app(WebhookDestinationPolicy::class));

        Http::assertNothingSent();
        self::assertSame(OutboxEvent::STATUS_SKIPPED, $legacy->fresh()->status);
        $this->assertDatabaseCount('webhook_deliveries', 0);
    }
}
