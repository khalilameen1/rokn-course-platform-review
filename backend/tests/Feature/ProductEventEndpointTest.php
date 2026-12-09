<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\DeliverOutboxEvent;
use App\Models\OutboxEvent;
use App\Models\ProductEvent;
use App\Models\WebhookEndpoint;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

final class ProductEventEndpointTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('product_events', function (Blueprint $table): void {
            $table->id();
            $table->uuid('event_id')->unique();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->char('actor_key', 64)->nullable();
            $table->char('session_key', 64)->nullable();
            $table->string('event_name', 64);
            $table->string('source', 32);
            $table->string('screen_key', 64)->nullable();
            $table->string('campaign_key', 64)->nullable();
            $table->unsignedBigInteger('course_id')->nullable();
            $table->unsignedBigInteger('module_id')->nullable();
            $table->unsignedBigInteger('lesson_id')->nullable();
            $table->unsignedBigInteger('project_id')->nullable();
            $table->unsignedSmallInteger('milestone')->nullable();
            $table->integer('value')->nullable();
            $table->timestamp('occurred_at');
            $table->timestamp('received_at');
        });
        Schema::create('webhook_endpoints', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('url');
            $table->text('secret')->nullable();
            $table->json('events')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        Schema::create('outbox_events', function (Blueprint $table): void {
            $table->id();
            $table->uuid('event_key')->unique();
            $table->string('topic', 96);
            $table->string('aggregate_type', 64)->nullable();
            $table->string('aggregate_id', 96)->nullable();
            $table->json('payload');
            $table->string('status', 24);
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('available_at')->nullable();
            $table->timestamp('dispatched_at')->nullable();
            $table->timestamp('locked_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->char('last_error_fingerprint', 64)->nullable();
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('outbox_events');
        Schema::dropIfExists('webhook_endpoints');
        Schema::dropIfExists('product_events');
        parent::tearDown();
    }

    public function test_mobile_contract_is_privacy_safe_idempotent_and_outboxed(): void
    {
        Queue::fake();
        WebhookEndpoint::query()->create([
            'name' => 'Catalogue', 'url' => 'https://webhook.test', 'events' => ['product.course_opened'],
        ]);
        $eventId = (string) Str::uuid();
        $session = (string) Str::uuid();
        $payload = [
            'event_id' => $eventId,
            'session_key' => $session,
            'event_name' => 'course_opened',
            'source' => 'app',
            'screen_key' => 'home',
            'course_id' => 42,
            'occurred_at' => now()->toIso8601String(),
        ];

        $this->postJson('/api/v1/product-events', $payload)
            ->assertStatus(202)
            ->assertJson(['accepted' => true, 'accepted_count' => 1, 'duplicate_count' => 0]);

        $event = ProductEvent::query()->sole();
        self::assertSame(64, strlen((string) $event->actor_key));
        self::assertSame(64, strlen((string) $event->session_key));
        self::assertNotSame($session, $event->session_key);
        self::assertSame('product.course_opened', OutboxEvent::query()->sole()->topic);
        Queue::assertPushed(DeliverOutboxEvent::class, 1);

        $this->postJson('/api/v1/product-events', $payload)
            ->assertStatus(202)
            ->assertJson(['accepted_count' => 0, 'duplicate_count' => 1]);
        self::assertSame(1, ProductEvent::query()->count());
        self::assertSame(1, OutboxEvent::query()->count());

        $payload['event_name'] = 'home_viewed';
        $this->postJson('/api/v1/product-events', $payload)->assertStatus(409);
    }

    public function test_unsubscribed_events_are_retained_without_dispatch_and_future_time_is_clamped(): void
    {
        Queue::fake();
        $this->freezeSecond();
        foreach ([
            ['events' => ['other.topic'], 'is_active' => true],
            ['events' => ['*'], 'is_active' => false],
        ] as $subscription) {
            WebhookEndpoint::query()->create($subscription + ['name' => 'Catalogue', 'url' => 'https://webhook.test']);
        }
        $payload = [
            'event_id' => (string) Str::uuid(), 'session_key' => (string) Str::uuid(),
            'event_name' => 'home_viewed', 'occurred_at' => now()->addHour()->toIso8601String(),
        ];

        $this->postJson('/api/v1/product-events', $payload)->assertAccepted();
        self::assertTrue(ProductEvent::query()->sole()->occurred_at->equalTo(now()));
        self::assertSame(0, OutboxEvent::query()->count());
        Queue::assertNothingPushed();

        $this->postJson('/api/v1/product-events', array_replace($payload, [
            'event_id' => (string) Str::uuid(), 'occurred_at' => now()->subDays(8)->toIso8601String(),
        ]))->assertUnprocessable();
    }

    public function test_public_client_cannot_impersonate_a_committed_server_purchase(): void
    {
        $this->postJson('/api/v1/product-events', [
            'event_id' => (string) Str::uuid(), 'session_key' => (string) Str::uuid(),
            'event_name' => 'purchase_completed', 'source' => 'server',
            'screen_key' => 'course_details', 'course_id' => 42,
            'occurred_at' => now()->toIso8601String(),
        ])->assertUnprocessable();
        self::assertSame(0, ProductEvent::query()->count());
    }

    public function test_public_sources_follow_the_shared_contract(): void
    {
        foreach (['app', 'web', 'notification'] as $source) {
            $this->postJson('/api/v1/product-events', [
                'event_id' => (string) Str::uuid(), 'session_key' => (string) Str::uuid(),
                'event_name' => 'course_opened', 'source' => $source, 'occurred_at' => now()->toIso8601String(),
            ])->assertAccepted();
        }
        self::assertSame(['app', 'web', 'notification'], ProductEvent::query()->orderBy('id')->pluck('source')->all());
        foreach (['dashboard', 'system', 'server'] as $source) {
            $this->postJson('/api/v1/product-events', [
                'event_id' => (string) Str::uuid(), 'session_key' => (string) Str::uuid(),
                'event_name' => 'course_opened', 'source' => $source, 'occurred_at' => now()->toIso8601String(),
            ])->assertUnprocessable()->assertJsonValidationErrors('source');
        }
    }

    public function test_batch_contract_rejects_unbounded_or_free_form_data(): void
    {
        Queue::fake();
        $base = [
            'session_key' => (string) Str::uuid(),
            'source' => 'app',
            'occurred_at' => now()->toIso8601String(),
        ];
        $events = [
            $base + ['event_id' => (string) Str::uuid(), 'event_name' => 'home_viewed', 'screen_key' => 'home'],
            $base + [
                'event_id' => (string) Str::uuid(),
                'event_name' => 'lesson_milestone',
                'screen_key' => 'player',
                'lesson_id' => 7,
                'milestone' => 50,
            ],
        ];

        $this->postJson('/api/v1/product-events', ['events' => $events])
            ->assertStatus(202)
            ->assertJson(['accepted_count' => 2]);

        $valid = $base + [
            'event_id' => (string) Str::uuid(), 'event_name' => 'course_opened', 'screen_key' => 'player',
        ];
        $invalid = array_replace($valid, ['event_id' => (string) Str::uuid(), 'screen_key' => 'reels']);
        $mixed = ['events' => [$events[0], $invalid, $valid]];
        $this->postJson('/api/v1/product-events', $mixed)->assertStatus(202)
            ->assertJson(['accepted_count' => 1, 'invalid_count' => 1, 'duplicate_count' => 1]);
        $this->postJson('/api/v1/product-events', $mixed)->assertStatus(202)
            ->assertJson(['accepted_count' => 0, 'invalid_count' => 1, 'duplicate_count' => 2]);
        $this->assertDatabaseMissing('product_events', ['event_id' => $invalid['event_id']]);
        self::assertSame(3, ProductEvent::query()->count());
        self::assertSame(0, OutboxEvent::query()->count());

        $events[0]['message'] = 'raw text is forbidden';
        $this->postJson('/api/v1/product-events', ['events' => [$events[0]]])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['events.0.payload']);

        $events[0] = array_merge($base, [
            'event_id' => (string) Str::uuid(),
            'event_name' => 'home_viewed',
            'source' => 'system',
        ]);
        $this->postJson('/api/v1/product-events', ['events' => [$events[0]]])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['events.0.source']);
    }
}
