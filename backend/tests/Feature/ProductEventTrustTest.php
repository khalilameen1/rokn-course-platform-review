<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\DeliverOutboxEvent;
use App\Jobs\SendPostHogJourneys;
use App\Models\OutboxEvent;
use App\Models\ProductEvent;
use App\Models\User;
use App\Models\WebhookEndpoint;
use App\Services\OutboxService;
use App\Services\ProductAnalyticsService;
use App\Services\ProductEventService;
use App\Services\WebhookDestinationPolicy;
use App\Support\ReportPeriod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

final class ProductEventTrustTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::preventStrayRequests();
        Http::fake(['posthog.test/batch/' => Http::response(['status' => 'Ok'])]);
        config(['services.posthog.host' => 'http://posthog.test', 'services.posthog.project_token' => 'test']);
        WebhookEndpoint::query()->create([
            'name' => 'Events', 'url' => 'https://webhook.test', 'secret' => str_repeat('s', 32),
            'events' => ['*'], 'is_active' => true,
        ]);
    }

    public function test_client_achievements_remain_ingestion_diagnostics_without_creating_cohorts_or_deliveries(): void
    {
        foreach (['project_submitted', 'project_passed', 'certificate_issued', 'grant_claimed', 'module_completed'] as $name) {
            $this->postJson('/api/v1/product-events', $this->event($name, 'app'))->assertAccepted();
        }

        $report = app(ProductAnalyticsService::class)->overview(period: ReportPeriod::fromKey('all'));
        self::assertSame(5, $report['quality']['events']);
        self::assertSame(0, $report['cohorts']->sum('actors'));
        foreach (['project_submitted', 'project_passed', 'certificate_issued'] as $name) {
            self::assertSame(0, collect($report['activity'])->firstWhere('event', $name)['total']);
        }
        $this->assertDatabaseCount('outbox_events', 0);
        (new SendPostHogJourneys)->handle();
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_pending_product_deliveries_recheck_the_same_trust_policy(): void
    {
        foreach ([
            ['project_submitted', 'app'], ['project_passed', 'app'], ['certificate_issued', 'app'],
            ['grant_claimed', 'app'], ['module_completed', 'app'], ['purchase_completed', 'app'],
            ['course_opened', 'system'], ['unknown_event', 'app'], ['unknown_event', 'server'],
        ] as [$name, $source]) {
            $event = app(OutboxService::class)->record('product.'.$name, ['source' => $source]);
            (new DeliverOutboxEvent($event->id))->handle(app(WebhookDestinationPolicy::class));
            self::assertSame(OutboxEvent::STATUS_SKIPPED, $event->fresh()->status, $name.' '.$source);
        }
        Http::assertNothingSent();
        $this->assertDatabaseCount('webhook_deliveries', 0);
    }

    public function test_browsing_and_confirmed_transitions_have_the_same_report_and_delivery_eligibility(): void
    {
        $events = app(ProductEventService::class);
        $user = User::query()->forceCreate(['role' => 'user', 'active' => true]);
        $accepted = [];
        foreach (['app', 'web', 'notification'] as $source) {
            $accepted[] = $events->record($this->event('course_opened', $source))->event_id;
        }
        foreach (['checkout_quoted', 'purchase_started', 'purchase_completed', 'lesson_started', 'lesson_completed',
            'project_submitted', 'project_passed', 'certificate_issued', 'grant_claimed', 'module_completed'] as $name) {
            $accepted[] = $events->record($this->event($name, 'server'), $user)->event_id;
        }
        foreach ([['unknown_event', 'app'], ['course_opened', 'system'], ['unknown_event', 'server']] as [$name, $source]) {
            $events->record($this->event($name, $source));
        }

        self::assertSame($accepted, ProductEvent::query()->trustedTransitions()->orderBy('id')->pluck('event_id')->all());
        self::assertSame($accepted, OutboxEvent::query()->orderBy('id')->get()->pluck('payload.event_id')->all());
        $report = app(ProductAnalyticsService::class)->overview(period: ReportPeriod::fromKey('all'));
        self::assertSame(4, $report['cohorts']->sum('actors'));
        (new SendPostHogJourneys)->handle();
        Http::assertSentCount(1);
        Http::assertSent(fn ($request): bool => array_column($request['batch'], 'uuid') === $accepted);
        self::assertSame($accepted, ProductEvent::query()->whereNotNull('posthog_accepted_at')->orderBy('id')->pluck('event_id')->all());
    }

    private function event(string $name, string $source): array
    {
        return [
            'event_id' => (string) Str::uuid(), 'session_key' => (string) Str::uuid(),
            'event_name' => $name, 'source' => $source, 'occurred_at' => now()->toIso8601String(),
        ];
    }
}
