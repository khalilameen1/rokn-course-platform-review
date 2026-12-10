<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Data\NotificationAuthoringInput;
use App\Jobs\DeliverStudentNotificationChunk;
use App\Jobs\SendStudentNotification;
use App\Jobs\SendUserPushNotification;
use App\Models\Course;
use App\Models\FinancialEntitlementHold;
use App\Models\NotificationCampaign;
use App\Models\NotificationCampaignRecipient;
use App\Models\StudentNotification;
use App\Services\AdminNotificationCampaignAuthoringService;
use App\Services\CourseContentNotificationService;
use App\Services\CoursePublishingService;
use App\Services\NotificationCampaignService;
use App\Services\StudentNotificationPresentationService;
use App\Support\NotificationAudience;
use App\Support\NotificationCampaignIntent;
use App\Support\NotificationRecipientSelector;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Kreait\Firebase\Contract\Messaging;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\EnrolledCourseWorkflowTestCase;

final class NotificationCampaignDeliveryTest extends EnrolledCourseWorkflowTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('notification_campaigns', function (Blueprint $table): void {
            $table->id();
            $table->string('delivery_key', 64)->unique();
            $table->string('notification_type', 64);
            $table->string('audience', 32)->default('all');
            $table->unsignedBigInteger('course_id')->nullable();
            $table->string('notifiable_type')->nullable();
            $table->unsignedBigInteger('notifiable_id')->nullable();
            $table->json('user_ids')->nullable();
            $table->json('exclude_user_ids')->nullable();
            $table->unsignedBigInteger('authored_by')->nullable();
            $table->string('title_ar');
            $table->string('title_en')->nullable();
            $table->text('message_ar');
            $table->text('message_en')->nullable();
            $table->string('action_label_ar', 80)->nullable();
            $table->string('action_label_en', 80)->nullable();
            $table->text('link')->nullable();
            $table->text('image_url')->nullable();
            $table->string('status', 24)->default('queued');
            $table->unsignedInteger('recipients_count')->default(0);
            $table->unsignedInteger('inbox_count')->default(0);
            $table->unsignedInteger('resolved_count')->default(0);
            $table->unsignedInteger('skipped_count')->default(0);
            $table->unsignedTinyInteger('retry_count')->default(0);
            $table->timestamp('scheduled_at')->nullable();
            $table->unsignedBigInteger('selection_cursor')->default(0);
            $table->timestamp('selection_finished_at')->nullable();
            $table->timestamp('queued_at')->nullable();
            $table->timestamp('coordinator_finished_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->string('failure_code', 64)->nullable();
            $table->timestamps();
        });
        Schema::create('notification_campaign_recipients', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('notification_campaign_id');
            $table->unsignedBigInteger('user_id');
            $table->string('status', 24)->default('pending');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->string('resolution_code', 64)->nullable();
            $table->timestamp('claimed_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
            $table->unique(['notification_campaign_id', 'user_id']);
        });
        Log::spy();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        foreach ([
            'notification_campaign_recipients',
            'notification_campaigns',
        ] as $table) {
            Schema::dropIfExists($table);
        }
        parent::tearDown();
    }

    public function test_large_broadcast_is_split_into_bounded_queue_jobs(): void
    {
        $now = now();
        $rows = [];
        for ($index = 1; $index <= 1001; $index++) {
            $rows[] = [
                'name' => 'Student '.$index,
                'email' => 'student-'.$index.'@example.com',
                'role' => 'client',
                'active' => true,
                'notifications_status' => true,
                'marketing_notifications_enabled' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        foreach (array_chunk($rows, 100) as $chunk) {
            DB::table('users')->insert($chunk);
        }
        Queue::fake([DeliverStudentNotificationChunk::class]);
        $this->notificationCampaign('broadcast:test:1001', [
            'notification_type' => 'admin_broadcast',
        ]);

        $job = new SendStudentNotification('broadcast:test:1001');
        $job->handle();

        Queue::assertPushed(DeliverStudentNotificationChunk::class, 3);
        $queued = Queue::pushed(DeliverStudentNotificationChunk::class);
        foreach ($queued as $queuedJob) {
            $reflection = new \ReflectionProperty($queuedJob, 'userIds');
            $reflection->setAccessible(true);
            self::assertLessThanOrEqual(500, count($reflection->getValue($queuedJob)));
        }
    }

    public function test_course_notification_service_queues_a_selector_instead_of_enrollment_ids(): void
    {
        $this->allowPublishedCourseNotification();
        $course = $this->course();
        $student = $this->user('service-selector@example.com');
        DB::table('course_enrollments')->insert([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        Queue::fake([SendStudentNotification::class]);

        CourseContentNotificationService::notifyCourseUpdate($course);

        $campaign = NotificationCampaign::query()
            ->where('course_id', $course->id)
            ->where('notification_type', 'course_update')
            ->firstOrFail();
        self::assertSame([], $campaign->user_ids);
        self::assertSame((int) $course->id, (int) $campaign->course_id);
        self::assertSame(NotificationAudience::ENROLLED, $campaign->audience);

        $queued = collect(Queue::pushed(SendStudentNotification::class))
            ->contains(fn (SendStudentNotification $job): bool => $this->jobProperty($job, 'deliveryKey') === $campaign->delivery_key
            );
        $campaign->refresh();
        self::assertTrue(
            $queued || $campaign->status === NotificationCampaign::STATUS_SCHEDULED,
            'Course notification must be queued now or durably scheduled after quiet hours.'
        );
        if (! $queued) {
            self::assertNotNull($campaign->scheduled_at);
        }
    }

    public function test_admin_course_broadcast_queues_audience_selector_without_materializing_ids(): void
    {
        $this->allowPublishedCourseNotification();
        $course = $this->course();
        $student = $this->user('admin-selector@example.com');
        DB::table('course_enrollments')->insert([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        Queue::fake([SendStudentNotification::class]);
        $admin = $this->user('notification-admin@example.com');
        $admin->forceFill(['role' => 'admin'])->save();
        $input = NotificationAuthoringInput::fromValidated((int) $admin->id, [
            'title_ar' => 'جرّب الكورس',
            'message_ar' => 'ابدأ أول خطوة الآن',
            'course_id' => $course->id,
            'audience' => 'not_enrolled',
            'authoring_request_id' => (string) Str::uuid(),
            'confirm_send' => '1',
        ]);

        app(AdminNotificationCampaignAuthoringService::class)->author($input, static function (): void {});

        $campaign = NotificationCampaign::query()
            ->where('course_id', $course->id)
            ->where('audience', NotificationAudience::NOT_ENROLLED)
            ->firstOrFail();
        self::assertSame([], $campaign->user_ids);
        self::assertSame([], $campaign->exclude_user_ids);

        $queued = collect(Queue::pushed(SendStudentNotification::class))
            ->contains(fn (SendStudentNotification $job): bool => $this->jobProperty($job, 'deliveryKey') === $campaign->delivery_key
            );
        $campaign->refresh();
        self::assertTrue(
            $queued || $campaign->status === NotificationCampaign::STATUS_SCHEDULED,
            'Admin notification must be queued now or durably scheduled after quiet hours.'
        );
        if (! $queued) {
            self::assertNotNull($campaign->scheduled_at);
        }
    }

    public function test_worker_resolves_course_audiences_with_chunked_queries(): void
    {
        $course = $this->course();
        $enrolled = $this->user('enrolled-selector@example.com');
        $notEnrolled = $this->user('not-enrolled-selector@example.com');
        DB::table('course_enrollments')->insert([
            'user_id' => $enrolled->id,
            'course_id' => $course->id,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Queue::fake([DeliverStudentNotificationChunk::class]);
        $this->notificationCampaign('course-selector:enrolled', [
            'notification_type' => 'course_update',
            'audience' => NotificationAudience::ENROLLED,
            'course_id' => $course->id,
            'notifiable_type' => Course::class,
            'notifiable_id' => $course->id,
        ]);
        $enrolledJob = new SendStudentNotification('course-selector:enrolled');
        $enrolledJob->handle();

        Queue::assertPushed(DeliverStudentNotificationChunk::class, function (DeliverStudentNotificationChunk $job) use ($enrolled): bool {
            return $this->jobProperty($job, 'userIds') === [(int) $enrolled->id];
        });

        Queue::fake([DeliverStudentNotificationChunk::class]);
        $this->notificationCampaign('course-selector:not-enrolled', [
            'notification_type' => 'course_promotion',
            'audience' => NotificationAudience::NOT_ENROLLED,
            'course_id' => $course->id,
            'notifiable_type' => Course::class,
            'notifiable_id' => $course->id,
        ]);
        $notEnrolledJob = new SendStudentNotification('course-selector:not-enrolled');
        $notEnrolledJob->handle();

        Queue::assertPushed(DeliverStudentNotificationChunk::class, function (DeliverStudentNotificationChunk $job) use ($notEnrolled): bool {
            return $this->jobProperty($job, 'userIds') === [(int) $notEnrolled->id];
        });
    }

    public function test_course_campaign_excludes_an_account_level_financial_hold(): void
    {
        $course = $this->course();
        $student = $this->user('course-hold-selector@example.com');
        DB::table('financial_entitlement_holds')->insert([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'enrollment_id' => null,
            'status' => FinancialEntitlementHold::STATUS_ACTIVE,
            'entitlement_scope' => 'course',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        Queue::fake([DeliverStudentNotificationChunk::class]);
        $this->notificationCampaign('course-selector:financial-hold', [
            'notification_type' => 'course_promotion',
            'audience' => NotificationAudience::NOT_ENROLLED,
            'course_id' => $course->id,
            'notifiable_type' => Course::class,
            'notifiable_id' => $course->id,
        ]);

        (new SendStudentNotification('course-selector:financial-hold'))->handle();

        Queue::assertNotPushed(DeliverStudentNotificationChunk::class);
        self::assertSame(
            NotificationCampaign::STATUS_COMPLETED,
            NotificationCampaign::query()
                ->where('delivery_key', 'course-selector:financial-hold')
                ->value('status')
        );
    }

    public function test_explicit_audience_is_bounded_and_failure_logs_no_user_ids(): void
    {
        $this->notificationCampaign('account-notice:test', [
            'notification_type' => 'account_notice',
            'user_ids' => [37, 42],
        ]);
        $job = new SendStudentNotification('account-notice:test');

        $job->failed(new \RuntimeException('test failure'));

        Log::shouldHaveReceived('error')->with(
            'SendStudentNotification job failed',
            Mockery::on(static function (array $context): bool {
                return ($context['delivery_key'] ?? null) === 'account-notice:test'
                    && ! array_key_exists('user_ids', $context)
                    && ! array_key_exists('explicit_user_ids_count', $context);
            })
        )->once();

        $this->expectException(\InvalidArgumentException::class);
        app(NotificationCampaignService::class)->queue(new NotificationCampaignIntent(
            notificationType: 'account_notice',
            deliveryKey: 'account-notice:too-large',
            audience: new NotificationAudience(
                selector: NotificationAudience::ALL,
                userIds: range(1, NotificationAudience::MAX_EXPLICIT_USER_IDS + 1)
            ),
            titleAr: 'تنبيه',
            titleEn: 'Notice',
            messageAr: 'راجع حسابك',
            messageEn: 'Review your account'
        ));
    }

    public function test_chunk_retry_creates_one_inbox_row_per_user_and_delivery_key(): void
    {
        $first = $this->user('first@example.com');
        $second = $this->user('second@example.com');
        Queue::fake([SendUserPushNotification::class]);
        $campaign = $this->notificationCampaign('broadcast:retry-safe', [
            'notification_type' => 'admin_broadcast',
            'status' => NotificationCampaign::STATUS_DELIVERING,
            'recipients_count' => 2,
            'selection_finished_at' => now(),
        ]);
        foreach ([$first, $second] as $student) {
            NotificationCampaignRecipient::query()->create([
                'notification_campaign_id' => $campaign->id,
                'user_id' => $student->id,
                'status' => NotificationCampaignRecipient::STATUS_PENDING,
            ]);
        }

        $job = new DeliverStudentNotificationChunk(
            [$first->id, $second->id],
            'broadcast:retry-safe'
        );
        $job->handle();
        $job->handle();

        self::assertSame(2, StudentNotification::query()->count());
        self::assertSame(2, StudentNotification::query()
            ->where('delivery_key', 'broadcast:retry-safe')
            ->distinct('user_id')
            ->count('user_id'));
    }

    #[DataProvider('recipientChanges')]
    public function test_recipient_preferences_are_rechecked_between_preview_and_delivery(
        string $type,
        array $changes,
        bool $receivesInbox
    ): void {
        $student = $this->user('recipient@example.com');
        Queue::fake([SendUserPushNotification::class]);
        $selected = NotificationRecipientSelector::students($type, NotificationAudience::ALL, null)
            ->pluck('id')->all();
        self::assertSame([$student->id], $selected);
        $key = 'campaign:changed-preferences';
        $campaign = $this->notificationCampaign($key, [
            'notification_type' => $type,
            'status' => NotificationCampaign::STATUS_DELIVERING,
            'recipients_count' => 1,
            'selection_finished_at' => now(),
        ]);
        NotificationCampaignRecipient::query()->create([
            'notification_campaign_id' => $campaign->id,
            'user_id' => $student->id,
            'status' => NotificationCampaignRecipient::STATUS_PENDING,
        ]);

        DB::table('users')->where('id', $student->id)->update($changes);
        self::assertSame($receivesInbox ? 1 : 0,
            NotificationRecipientSelector::students($type, NotificationAudience::ALL, null)->count());
        (new DeliverStudentNotificationChunk($selected, $key))->handle();

        self::assertSame($receivesInbox ? 1 : 0, StudentNotification::query()
            ->where('delivery_key', $key)->where('user_id', $student->id)->count());
        $this->assertDatabaseHas('notification_campaign_recipients', [
            'notification_campaign_id' => $campaign->id,
            'user_id' => $student->id,
            'status' => $receivesInbox
                ? NotificationCampaignRecipient::STATUS_INBOX
                : NotificationCampaignRecipient::STATUS_SKIPPED,
            'resolution_code' => $receivesInbox ? null : 'preference_or_course_changed',
        ]);
    }

    public static function recipientChanges(): array
    {
        return [
            'marketing opt-out' => ['admin_broadcast', ['marketing_notifications_enabled' => false], false],
            'inactive account' => ['admin_broadcast', ['active' => false], false],
            'staff account' => ['admin_broadcast', ['role' => 'admin'], false],
            'push disabled but inbox available' => ['admin_broadcast', ['notifications_status' => false], true],
            'service notice survives marketing opt-out' => ['service_notice', ['marketing_notifications_enabled' => false], true],
        ];
    }

    public function test_chunk_rechecks_course_audience_after_selection(): void
    {
        $course = $this->course();
        $student = $this->user('joined-after-campaign-selection@example.com');
        Queue::fake([SendUserPushNotification::class]);
        $campaign = $this->notificationCampaign('course-promotion:audience-drift', [
            'notification_type' => 'course_promotion',
            'audience' => NotificationAudience::NOT_ENROLLED,
            'course_id' => $course->id,
            'notifiable_type' => Course::class,
            'notifiable_id' => $course->id,
            'status' => NotificationCampaign::STATUS_DELIVERING,
            'recipients_count' => 1,
            'selection_finished_at' => now(),
        ]);
        NotificationCampaignRecipient::query()->create([
            'notification_campaign_id' => $campaign->id,
            'user_id' => $student->id,
            'status' => NotificationCampaignRecipient::STATUS_PENDING,
        ]);

        DB::table('course_enrollments')->insert([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        (new DeliverStudentNotificationChunk(
            [$student->id],
            'course-promotion:audience-drift'
        ))->handle();

        $this->assertDatabaseMissing('student_notifications', [
            'user_id' => $student->id,
            'delivery_key' => 'course-promotion:audience-drift',
        ]);
        $this->assertDatabaseHas('notification_campaign_recipients', [
            'notification_campaign_id' => $campaign->id,
            'user_id' => $student->id,
            'status' => NotificationCampaignRecipient::STATUS_SKIPPED,
            'resolution_code' => 'preference_or_course_changed',
        ]);
    }

    public function test_push_job_claim_is_at_most_once_across_retries(): void
    {
        $user = $this->user('push@example.com');
        DB::table('user_device_tokens')->insert([
            'user_id' => $user->id,
            'device_token' => 'push-once-token',
            'device_type' => 'android',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $messaging = Mockery::mock(Messaging::class);
        $messaging->shouldReceive('send')->once()->andReturn(['name' => 'push-once']);
        $this->app->instance(Messaging::class, $messaging);
        $notification = StudentNotification::query()->create([
            'user_id' => $user->id,
            'delivery_key' => 'push:once',
            'notification_type' => 'admin_message',
            'title_ar' => 'عنوان',
            'title_en' => 'Title',
            'message_ar' => 'رسالة',
            'message_en' => 'Message',
            'is_read' => false,
        ]);

        Carbon::setTestNow('2026-08-07 10:00:00');
        (new SendUserPushNotification($notification->id))->handle(
            app(StudentNotificationPresentationService::class)
        );
        $firstAttempt = $notification->fresh()->push_attempted_at;
        Carbon::setTestNow('2026-08-07 11:00:00');
        (new SendUserPushNotification($notification->id))->handle(
            app(StudentNotificationPresentationService::class)
        );

        self::assertNotNull($firstAttempt);
        self::assertTrue($firstAttempt->equalTo($notification->fresh()->push_attempted_at));
    }

    public function test_stalled_push_claim_is_quarantined_without_duplicate_delivery(): void
    {
        Queue::fake([SendUserPushNotification::class]);
        Carbon::setTestNow('2026-08-31 12:00:00');
        $user = $this->user('stalled-push@example.com');
        $user->forceFill(['notifications_status' => true, 'active' => true])->save();
        DB::table('user_device_tokens')->insert([
            'user_id' => $user->id,
            'device_token' => 'stalled-push-token',
            'device_type' => 'android',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $notification = StudentNotification::query()->create([
            'user_id' => $user->id,
            'delivery_key' => 'push:stalled',
            'notification_type' => 'service_notice',
            'title_ar' => 'عنوان',
            'title_en' => 'Title',
            'message_ar' => 'رسالة',
            'message_en' => 'Message',
            'is_read' => false,
            'push_attempted_at' => now()->subMinutes(20),
        ]);

        $this->artisan('notifications:retry-stalled')->assertExitCode(0);

        $notification->refresh();
        self::assertNotNull($notification->push_attempted_at);
        self::assertNotNull($notification->push_failed_at);
        self::assertSame('delivery_unknown_after_worker_loss', $notification->push_failure_code);
        Queue::assertNotPushed(SendUserPushNotification::class);
    }

    public function test_recipient_identity_survives_reordered_retries_and_exclusions(): void
    {
        $first = $this->user('included-recipient@example.com');
        $excluded = $this->user('excluded-recipient@example.com');
        Queue::fake([DeliverStudentNotificationChunk::class, SendUserPushNotification::class]);
        $campaign = $this->notificationCampaign('recipient-identity:retry', [
            'notification_type' => 'service_notice',
            'user_ids' => [$excluded->id, (string) $first->id, $first->id, 0, -1],
            'exclude_user_ids' => [(string) $excluded->id, $excluded->id, 0],
        ]);
        (new SendStudentNotification($campaign->delivery_key))->handle();
        self::assertSame([(int) $first->id], $campaign->recipients()->pluck('user_id')->map(fn ($id): int => (int) $id)->all());

        $chunk = new DeliverStudentNotificationChunk([$excluded->id, $first->id, $first->id, 0, -1], $campaign->delivery_key);
        $reordered = new DeliverStudentNotificationChunk([$first->id, $excluded->id], $campaign->delivery_key);
        self::assertSame($chunk->uniqueId(), $reordered->uniqueId());
        self::assertNotSame($chunk->uniqueId(), (new DeliverStudentNotificationChunk([$first->id], $campaign->delivery_key))->uniqueId());
        self::assertNotSame($chunk->uniqueId(), (new DeliverStudentNotificationChunk([$first->id, $excluded->id], 'other-campaign'))->uniqueId());
        $chunk->handle();
        $reordered->handle();
        self::assertSame((int) $first->id, (int) $campaign->notifications()->sole()->user_id);
        self::assertSame(NotificationCampaign::STATUS_COMPLETED, $campaign->fresh()->status);
    }

    public static function courseChangesBeforeDelivery(): array
    {
        return [
            'hidden promotion' => ['all', false, 'hidden', false],
            'hidden enrolled' => ['enrolled', false, 'hidden', true],
            'hidden individual' => ['all', true, 'hidden', true],
            'unpublished individual' => ['all', true, 'unpublished', false],
            'deleted individual' => ['all', true, 'deleted', false],
            'empty course' => ['enrolled', false, 'empty', false],
        ];
    }

    #[DataProvider('courseChangesBeforeDelivery')]
    public function test_course_eligibility_is_rechecked_at_delivery(
        string $audience, bool $individual, string $change, bool $delivers
    ): void {
        $course = $this->course();
        $student = $this->user('course-change@example.com');
        DB::table('course_enrollments')->insert([
            'user_id' => $student->id, 'course_id' => $course->id,
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        Queue::fake([DeliverStudentNotificationChunk::class, SendUserPushNotification::class]);
        $campaign = $this->notificationCampaign('course-change:delivery', [
            'notification_type' => 'service_notice', 'audience' => $audience,
            'course_id' => $course->id, 'user_ids' => $individual ? [$student->id] : [],
            'notifiable_type' => Course::class, 'notifiable_id' => $course->id,
        ]);
        (new SendStudentNotification($campaign->delivery_key))->handle();
        self::assertSame(1, $campaign->recipients()->count());
        match ($change) {
            'hidden' => $course->update(['is_catalog_visible' => false]),
            'unpublished' => $course->update(['is_coming_soon' => true]),
            'deleted' => $course->delete(),
            'empty' => $course->sections()->delete(),
        };
        (new DeliverStudentNotificationChunk([$student->id], $campaign->delivery_key))->handle();
        self::assertSame($delivers ? 1 : 0, $campaign->notifications()->count());
        self::assertSame($delivers ? 'inbox' : 'skipped', $campaign->recipients()->sole()->status);
    }

    public function test_automatic_campaigns_use_persisted_course_visibility_and_publication(): void
    {
        $this->allowPublishedCourseNotification();
        $course = $this->course();
        $course->fresh()->update(['is_catalog_visible' => false]);

        $promotion = CourseContentNotificationService::notifyNewCourse($course, 'course-hidden:promotion');
        $update = CourseContentNotificationService::notifyCourseUpdate($course, 'course-hidden:update');
        $course->fresh()->update(['is_coming_soon' => true]);
        $unpublishedUpdate = CourseContentNotificationService::notifyCourseUpdate($course, 'course-unpublished:update');
        $course->fresh()->update(['is_coming_soon' => false]);
        $course->fresh()->delete();
        $deletedUpdate = CourseContentNotificationService::notifyCourseUpdate($course, 'course-deleted:update');

        self::assertSame([
            'promotion' => false,
            'enrolled_update' => true,
            'unpublished_update' => false,
            'deleted_update' => false,
        ], [
            'promotion' => $promotion,
            'enrolled_update' => $update,
            'unpublished_update' => $unpublishedUpdate,
            'deleted_update' => $deletedUpdate,
        ]);
        $campaign = NotificationCampaign::query()->where('course_id', $course->id)->sole();
        self::assertSame(NotificationAudience::ENROLLED, $campaign->audience);
        self::assertSame('course-hidden:update', $campaign->delivery_key);
    }

    public function test_course_campaign_replay_returns_the_original_receipt_after_unlisting(): void
    {
        $this->allowPublishedCourseNotification();
        $course = $this->course();
        $author = $this->user('campaign-replay@example.test');
        $author->forceFill(['role' => 'admin'])->save();
        Queue::fake([SendStudentNotification::class]);
        $values = [
            'title_ar' => 'كورس جديد',
            'message_ar' => 'اطلع على محتوى الكورس',
            'course_id' => $course->id,
            'audience' => 'all',
            'authoring_request_id' => (string) Str::uuid(),
            'confirm_send' => '1',
        ];
        $receipts = [];
        $complete = static function (NotificationCampaign $campaign) use (&$receipts): void {
            $receipts[] = $campaign->id;
        };
        $writer = app(AdminNotificationCampaignAuthoringService::class);
        $submit = fn (array $fields): NotificationCampaign => $writer->author(
            NotificationAuthoringInput::fromValidated((int) $author->id, $fields),
            $complete,
        );

        $first = $submit($values);
        $course->update(['is_catalog_visible' => false]);
        self::assertSame($first->id, $submit($values)->id);

        foreach ([
            'authoring_request_id' => ['title_ar' => 'عنوان مختلف'],
            'course_id' => ['authoring_request_id' => (string) Str::uuid()],
        ] as $errorKey => $change) {
            try {
                $submit([...$values, ...$change]);
                self::fail('An edited replay or a new hidden-course promotion must be refused.');
            } catch (ValidationException $exception) {
                self::assertArrayHasKey($errorKey, $exception->errors());
            }
        }
        self::assertSame([$first->id, $first->id], $receipts);
        self::assertSame($first->id, NotificationCampaign::query()->sole()->id);
    }

    public static function hiddenCourseAudiences(): array
    {
        return [['all', false, false], ['enrolled', false, true], ['all', true, true]];
    }

    #[DataProvider('hiddenCourseAudiences')]
    public function test_authoring_applies_hidden_course_audience_policy(
        string $audience, bool $individual, bool $allowed
    ): void {
        $this->allowPublishedCourseNotification();
        $course = $this->course();
        $course->update(['is_catalog_visible' => false]);
        $admin = $this->user('campaign-author@example.com');
        $admin->forceFill(['role' => 'admin'])->save();
        $student = $this->user('campaign-recipient@example.com');
        Queue::fake([SendStudentNotification::class]);
        $input = NotificationAuthoringInput::fromValidated((int) $admin->id, [
            'title_ar' => 'تحديث الكورس', 'message_ar' => 'اطلع على محتوى الكورس',
            'course_id' => $course->id, 'audience' => $audience,
            'user_id' => $individual ? $student->id : null,
            'authoring_request_id' => (string) Str::uuid(), 'confirm_send' => '1',
        ]);
        try {
            $campaign = app(AdminNotificationCampaignAuthoringService::class)->author($input, static function (): void {});
            self::assertTrue($allowed);
            self::assertSame((int) $course->id, (int) $campaign->course_id);
        } catch (ValidationException $exception) {
            self::assertFalse($allowed);
            self::assertArrayHasKey('course_id', $exception->errors());
            self::assertSame(0, NotificationCampaign::query()->count());
        }
    }

    private function jobProperty(object $job, string $name): mixed
    {
        $property = new \ReflectionProperty($job, $name);
        $property->setAccessible(true);

        return $property->getValue($job);
    }

    private function allowPublishedCourseNotification(): void
    {
        $publishing = Mockery::mock(CoursePublishingService::class);
        $publishing->shouldReceive('audit')->andReturn(['ready' => true, 'issues' => []]);
        $this->app->instance(CoursePublishingService::class, $publishing);
    }

    /** @param array<string,mixed> $overrides */
    private function notificationCampaign(string $deliveryKey, array $overrides = []): NotificationCampaign
    {
        return NotificationCampaign::query()->create($overrides + [
            'delivery_key' => $deliveryKey,
            'notification_type' => 'admin_broadcast',
            'audience' => NotificationAudience::ALL,
            'user_ids' => [],
            'exclude_user_ids' => [],
            'title_ar' => 'عنوان',
            'title_en' => 'Title',
            'message_ar' => 'رسالة',
            'message_en' => 'Message',
            'link' => 'rokn://home',
            'action_label_ar' => 'افتح ركن',
            'action_label_en' => 'Open Rokn',
            'status' => NotificationCampaign::STATUS_QUEUED,
        ]);
    }
}
