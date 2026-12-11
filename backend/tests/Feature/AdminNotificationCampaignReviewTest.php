<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Data\NotificationAuthoringInput;
use App\Filament\Resources\NotificationCampaignResource;
use App\Http\Middleware\RequireAdminMfa;
use App\Jobs\SendStudentNotification;
use App\Models\NotificationCampaign;
use App\Models\NotificationCampaignRecipient;
use App\Models\User;
use App\Services\AdminNotificationCampaignAuthoringService;
use App\Services\NotificationCampaignService;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class AdminNotificationCampaignReviewTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::preventStrayRequests();
        $this->withoutMiddleware(RequireAdminMfa::class);
    }

    public function test_old_campaign_url_redirects_without_allowing_mutations(): void
    {
        $this->actingAs($this->user('admin'))
            ->get(route('admin.notifications.create'))
            ->assertRedirect(NotificationCampaignResource::getUrl('create'));
        $this->post('/dashboard/notifications', $this->payload())->assertMethodNotAllowed();
        foreach (['test', '1/retry', '1/cancel'] as $action) {
            $this->post('/dashboard/notifications/'.$action, $this->payload())->assertNotFound();
        }
        $this->get('/dashboard/notifications/audience-preview')->assertNotFound();
        Queue::assertNothingPushed();
    }

    public function test_past_schedule_is_rejected_and_a_near_future_schedule_waits(): void
    {
        $this->travelTo(Carbon::parse('2026-12-06 12:00:45', 'Africa/Cairo'));
        $this->actingAs($this->user('admin'));
        $writer = app(AdminNotificationCampaignAuthoringService::class);
        $authorId = (int) auth()->id();
        $submit = fn (array $body) => $writer->author(NotificationAuthoringInput::fromValidated($authorId, $body), static function (): void {});
        try {
            $submit($this->payload(['send_at' => '2026-12-05T12:00']));
            self::fail('A past schedule must not be accepted.');
        } catch (ValidationException $error) {
            self::assertArrayHasKey('send_at', $error->errors());
        }
        self::assertSame(0, NotificationCampaign::query()->count());

        $body = $this->payload(['send_at' => '2026-12-06T12:01']);
        $submit($body);
        self::assertSame(NotificationCampaign::STATUS_SCHEDULED, NotificationCampaign::query()->sole()->status);
        Queue::assertNotPushed(SendStudentNotification::class);
        $this->travel(20)->seconds();
        $this->artisan('notifications:dispatch-scheduled')->assertSuccessful();
        $submit($body);
        Queue::assertPushed(SendStudentNotification::class, 1);
    }

    public function test_scheduled_campaign_can_be_cancelled_and_is_never_released(): void
    {
        $campaign = $this->campaign(['status' => NotificationCampaign::STATUS_SCHEDULED, 'scheduled_at' => now()->subMinute()]);

        self::assertTrue(app(NotificationCampaignService::class)->cancel($campaign));
        self::assertSame(NotificationCampaign::STATUS_CANCELLED, $campaign->fresh()->status);

        $this->artisan('notifications:dispatch-scheduled')->assertExitCode(0);
        Queue::assertNotPushed(SendStudentNotification::class);

        // A coordinator already sitting in the queue must not claim it either.
        (new SendStudentNotification((string) $campaign->delivery_key))->handle();
        self::assertSame(NotificationCampaign::STATUS_CANCELLED, $campaign->fresh()->status);
        self::assertSame(0, NotificationCampaignRecipient::query()->count());
    }

    public function test_dispatch_failure_does_not_reschedule_a_campaign_cancelled_during_dispatch(): void
    {
        $campaign = $this->campaign(['status' => NotificationCampaign::STATUS_SCHEDULED, 'scheduled_at' => now()->subMinute()]);
        $this->mock(Dispatcher::class)
            ->shouldReceive('dispatch')->once()->andReturnUsing(function () use ($campaign): never {
                self::assertTrue(app(NotificationCampaignService::class)->cancel($campaign->fresh()));
                throw new \RuntimeException('Broker acknowledgement unavailable');
            });

        $this->artisan('notifications:dispatch-scheduled')->assertSuccessful();
        self::assertSame(NotificationCampaign::STATUS_CANCELLED, $campaign->fresh()->status);
    }

    public function test_started_campaigns_cannot_be_half_cancelled(): void
    {
        $service = app(NotificationCampaignService::class);
        $delivering = $this->campaign(['status' => NotificationCampaign::STATUS_DELIVERING, 'selection_cursor' => 7]);
        $retried = $this->campaign(['status' => NotificationCampaign::STATUS_QUEUED]);
        NotificationCampaignRecipient::query()->create([
            'notification_campaign_id' => $retried->id,
            'user_id' => $this->student()->id,
            'status' => NotificationCampaignRecipient::STATUS_INBOX,
        ]);
        $fresh = $this->campaign(['status' => NotificationCampaign::STATUS_QUEUED]);

        self::assertFalse($service->cancel($delivering));
        self::assertFalse($service->cancel($retried));
        self::assertTrue($service->cancel($fresh));
        self::assertSame(NotificationCampaign::STATUS_DELIVERING, $delivering->fresh()->status);
        self::assertSame(NotificationCampaign::STATUS_QUEUED, $retried->fresh()->status);
        self::assertSame(NotificationCampaign::STATUS_CANCELLED, $fresh->fresh()->status);

    }

    /** @param array<string, mixed> $overrides */
    private function payload(array $overrides = []): array
    {
        return array_filter([
            'authoring_request_id' => (string) Str::uuid(),
            'title_ar' => 'عنوان الإشعار',
            'message_ar' => 'رسالة الإشعار',
            'audience' => 'all',
            'notification_kind' => 'service',
            'confirm_send' => '1',
            ...$overrides,
        ], static fn ($value): bool => $value !== null);
    }

    /** @param array<string, mixed> $values */
    private function campaign(array $values): NotificationCampaign
    {
        return NotificationCampaign::query()->create([
            'delivery_key' => 'test-'.Str::uuid(),
            'notification_type' => 'service_notice',
            'audience' => 'all',
            'title_ar' => 'حملة', 'title_en' => 'Campaign',
            'message_ar' => 'نص', 'message_en' => 'Body',
            'user_ids' => [], 'exclude_user_ids' => [],
            ...$values,
        ]);
    }

    /** @param array<string, mixed> $values */
    private function student(array $values = []): User
    {
        return User::query()->forceCreate([
            'name' => 'Student', 'email' => Str::uuid().'@rokn.test', 'role' => 'client', 'active' => true,
            ...$values,
        ]);
    }

    private function user(string $role): User
    {
        return User::query()->forceCreate([
            'name' => 'Staff', 'email' => Str::uuid().'@rokn.test', 'role' => $role, 'active' => true,
        ]);
    }
}
