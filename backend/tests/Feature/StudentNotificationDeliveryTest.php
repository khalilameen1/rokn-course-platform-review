<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Resources\StudentNotificationResource;
use App\Jobs\SendUserPushNotification;
use App\Models\StudentNotification;
use App\Models\User;
use App\Services\StudentNotificationPresentationService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Kreait\Firebase\Contract\Messaging;
use Kreait\Firebase\Exception\Messaging\NotFound;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class StudentNotificationDeliveryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::clear();

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->nullable();
            $table->string('email')->nullable()->unique();
            $table->string('role')->default('client');
            $table->boolean('active')->default(true);
            $table->boolean('notifications_status')->default(true);
            $table->boolean('marketing_notifications_enabled')->default(true);
            $table->string('preferred_locale', 5)->default('ar');
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('user_device_tokens', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('device_token')->unique();
            $table->string('device_type')->nullable();
            $table->string('device_os')->nullable();
            $table->string('device_id')->nullable();
            $table->timestamps();
        });
        Schema::create('notification_campaigns', function (Blueprint $table): void {
            $table->id();
            $table->string('delivery_key', 64)->unique();
        });
        Schema::create('student_notifications', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('delivery_key', 64)->nullable();
            $table->string('notification_type');
            $table->string('notifiable_type')->nullable();
            $table->unsignedBigInteger('notifiable_id')->nullable();
            $table->string('title_ar');
            $table->string('title_en');
            $table->text('message_ar');
            $table->text('message_en');
            $table->string('link')->nullable();
            $table->string('image_url')->nullable();
            $table->string('action_label_ar')->nullable();
            $table->string('action_label_en')->nullable();
            $table->boolean('is_read')->default(false);
            $table->timestamp('read_at')->nullable();
            $table->timestamp('push_attempted_at')->nullable();
            $table->unsignedSmallInteger('push_attempts')->default(0);
            $table->timestamp('push_sent_at')->nullable();
            $table->timestamp('push_failed_at')->nullable();
            $table->string('push_failure_code', 64)->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'delivery_key']);
        });
        Schema::create('notification_push_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('student_notification_id');
            $table->unsignedBigInteger('user_device_token_id');
            $table->string('token_fingerprint', 64);
            $table->string('device_os', 20)->nullable();
            $table->string('status', 24)->default('pending');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('attempted_at')->nullable();
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->string('failure_code', 64)->nullable();
            $table->timestamps();
            $table->unique(['student_notification_id', 'user_device_token_id']);
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Schema::dropIfExists('notification_push_deliveries');
        Schema::dropIfExists('student_notifications');
        Schema::dropIfExists('notification_campaigns');
        Schema::dropIfExists('user_device_tokens');
        Schema::dropIfExists('users');

        parent::tearDown();
    }

    public function test_legacy_claim_is_quarantined_after_per_device_ledger_migration(): void
    {
        Queue::fake([SendUserPushNotification::class]);
        Carbon::setTestNow('2026-09-02 12:00:00');
        $user = $this->user('legacy-claimed-push@example.com');
        $notification = $this->notification($user, 'push:legacy-claimed', [
            'push_attempted_at' => now()->subMinutes(20),
        ]);

        $this->artisan('notifications:retry-stalled')->assertExitCode(0);

        $notification->refresh();
        self::assertNull($notification->push_sent_at);
        self::assertNotNull($notification->push_failed_at);
        self::assertSame('delivery_unknown_after_worker_loss', $notification->push_failure_code);
        Queue::assertNotPushed(SendUserPushNotification::class);
    }

    public function test_expired_device_claims_settle_without_losing_an_accepted_sibling(): void
    {
        Queue::fake();
        $user = $this->user('expired@example.com');
        $notification = $this->notification($user, 'push:expired');
        DB::table('student_notifications')->where('id', $notification->id)->update(['created_at' => now()->subDays(8)]);
        foreach (['accepted', 'retryable'] as $status) {
            DB::table('notification_push_deliveries')->insert([
                'student_notification_id' => $notification->id,
                'user_device_token_id' => $this->token($user, $status),
                'token_fingerprint' => hash('sha256', $status),
                'status' => $status, 'accepted_at' => $status === 'accepted' ? now()->subDays(8) : null,
            ]);
        }
        (new SendUserPushNotification($notification->id))->handle(app(StudentNotificationPresentationService::class));
        $this->artisan('notifications:retry-stalled')->assertSuccessful();

        $this->assertDatabaseHas('notification_push_deliveries', ['status' => 'superseded', 'failure_code' => 'delivery_window_expired']);
        $notification->refresh();
        self::assertNotNull($notification->push_sent_at);
        self::assertNotNull($notification->push_failed_at);
        self::assertSame('partial_delivery', $notification->push_failure_code);
        Queue::assertNothingPushed();
    }

    public function test_accepted_device_repairs_the_parent_without_replaying_to_a_new_token(): void
    {
        Queue::fake([SendUserPushNotification::class]);
        $user = $this->user('accepted@example.com');
        $notification = $this->notification($user, 'push:accepted');
        $acceptedAt = now()->subHour()->startOfSecond();
        DB::table('notification_push_deliveries')->insert([
            'student_notification_id' => $notification->id,
            'user_device_token_id' => $this->token($user, 'accepted'),
            'token_fingerprint' => hash('sha256', 'accepted'),
            'status' => 'accepted', 'attempted_at' => $acceptedAt, 'accepted_at' => $acceptedAt,
        ]);
        $this->token($user, 'newly-bound');

        $this->artisan('notifications:retry-stalled')->assertSuccessful();

        self::assertEquals($acceptedAt->getTimestamp(), $notification->fresh()->push_sent_at->getTimestamp());
        Queue::assertNothingPushed();
        (new SendUserPushNotification($notification->id))->handle(app(StudentNotificationPresentationService::class));
        self::assertSame(1, $notification->pushDeliveries()->count());
    }

    public function test_scheduler_finishes_an_old_unknown_delivery_without_contacting_the_provider_again(): void
    {
        Queue::fake([SendUserPushNotification::class]);
        $user = $this->user('unknown@example.com');
        $notification = $this->notification($user, 'push:unknown');
        DB::table('notification_push_deliveries')->insert([
            'student_notification_id' => $notification->id,
            'user_device_token_id' => $this->token($user, 'unknown'),
            'token_fingerprint' => hash('sha256', 'unknown'),
            'status' => 'unknown', 'attempts' => 1,
            'attempted_at' => now()->subHours(2),
            'failed_at' => now()->subHour(), 'updated_at' => now()->subHour(),
        ]);

        $this->artisan('notifications:retry-stalled')->assertSuccessful();
        $notification->refresh();
        self::assertSame('delivery_unknown_after_worker_loss', $notification->push_failure_code);
        self::assertNotNull($notification->push_failed_at);
        $failedAt = $notification->push_failed_at;
        $this->travel(2)->minutes();
        $this->artisan('notifications:retry-stalled')->assertSuccessful();
        self::assertEquals($failedAt, $notification->fresh()->push_failed_at);
        Queue::assertNothingPushed();
    }

    public function test_retirement_rechecks_both_preference_and_delivery_status_after_selection(): void
    {
        Queue::fake([SendUserPushNotification::class]);
        $ids = [];
        foreach (['preference', 'status'] as $case) {
            $user = $this->user($case.'@example.com');
            $user->update(['notifications_status' => false]);
            $notification = $this->notification($user, 'push:'.$case);
            $ids[$case] = [
                'user' => $user->id,
                'delivery' => DB::table('notification_push_deliveries')->insertGetId([
                    'student_notification_id' => $notification->id,
                    'user_device_token_id' => $this->token($user, $case),
                    'token_fingerprint' => hash('sha256', $case),
                    'status' => 'pending',
                ]),
            ];
        }

        $changed = false;
        DB::listen(function ($query) use (&$changed, $ids): void {
            if ($changed || ! str_starts_with(strtolower($query->sql), 'select')
                || ! preg_match('/^select .*? from ["`]notification_push_deliveries["`] where/i', $query->sql)
                || ! str_contains(strtolower($query->sql), 'not in')
                || ! str_contains($query->sql, 'notifications_status')
                || ! str_contains($query->sql, '5000')) {
                return;
            }

            $changed = true;
            DB::table('users')->where('id', $ids['preference']['user'])->update(['notifications_status' => true]);
            DB::table('notification_push_deliveries')->where('id', $ids['status']['delivery'])
                ->update(['status' => 'accepted', 'accepted_at' => now()]);
        });

        $this->artisan('notifications:retry-stalled')->assertExitCode(0);

        self::assertTrue($changed);
        $this->assertDatabaseHas('notification_push_deliveries', ['id' => $ids['preference']['delivery'], 'status' => 'pending']);
        $this->assertDatabaseHas('notification_push_deliveries', ['id' => $ids['status']['delivery'], 'status' => 'accepted']);
    }

    public function test_unregistered_response_does_not_delete_a_token_rotated_in_flight(): void
    {
        $user = $this->user('rotated-push@example.com');
        $tokenId = $this->token($user, 'stale-device-token');
        $notification = $this->notification($user, 'push:token-rotated-in-flight');
        $this->fakeUnregisteredResponseAfterRotation(
            $tokenId,
            'fresh-device-token'
        );

        (new SendUserPushNotification($notification->id))->handle(
            app(StudentNotificationPresentationService::class)
        );

        $this->assertDatabaseHas('user_device_tokens', [
            'id' => $tokenId,
            'user_id' => $user->id,
            'device_token' => 'fresh-device-token',
        ]);
        $this->assertDatabaseHas('notification_push_deliveries', [
            'student_notification_id' => $notification->id,
            'status' => 'failed',
            'failure_code' => 'token_unregistered',
        ]);
        self::assertNull($notification->fresh()->push_sent_at);
        self::assertNotNull($notification->fresh()->push_failed_at);
    }

    public static function authoredNotificationCopy(): array
    {
        return [
            ['دورة SQLSTATE', 'تعلّم SQLSTATE وقراءة stack trace'],
            ['وسم <html>', 'ابدأ من <html> ثم <body>'],
            ['Grease Pencil', 'Grease Pencil'],
            ['Blender: Grease Pencil', "الخطوط: التلوين، الإضاءة؛ الحركة\nالمشروع الأول\nراجع المثال\nثم طبّق"],
            ['دورة Blender: Grease Pencil', "الأول\nالثاني\nالثالث\nالرابع"],
            ['Firebase وOpenRouter', 'ربط Firebase مع OpenRouter باستخدام API_KEY'],
            ['ريلز 2026', 'جرّب const limit=3 في المثال'],
            ['مثال برمجي', 'const limit=3'],
        ];
    }

    #[DataProvider('authoredNotificationCopy')]
    public function test_inbox_resource_preserves_authored_course_names_and_message(string $title, string $message): void
    {
        $user = $this->user('authored-inbox@example.com');
        $notification = $this->notification($user, 'authored:inbox', [
            'title_ar' => $title,
            'message_ar' => $message,
            'title_en' => 'English title',
            'message_en' => 'English message',
        ]);

        DB::table('notification_campaigns')->insert(['delivery_key' => 'authored:inbox']);
        $request = Request::create('/api/v1/notifications');
        $request->headers->set('Accept-Language', 'ar');
        $payload = (new StudentNotificationResource($notification))->toArray($request);
        self::assertSame('authored:inbox', $payload['campaign_id']);
        self::assertSame($title, $payload['title']);
        self::assertSame($message, $payload['message']);
        self::assertSame($title, $payload['title_ar']);
        self::assertSame($message, $payload['message_ar']);

        $request->headers->set('Accept-Language', 'en');
        $english = (new StudentNotificationResource($notification))->toArray($request);
        self::assertSame('English title', $english['title']);
        self::assertSame('English message', $english['message']);
        self::assertSame($payload['link'], $english['link']);
    }

    #[DataProvider('authoredNotificationCopy')]
    public function test_push_preserves_the_same_authored_copy_as_the_inbox(string $title, string $message): void
    {
        $user = $this->user('authored-push@example.com');
        $this->token($user, 'authored-push-token');
        $notification = $this->notification($user, 'authored:push', [
            'title_ar' => $title,
            'message_ar' => $message,
            'title_en' => 'English title',
            'message_en' => 'English message',
        ]);
        $sent = null;
        $messaging = Mockery::mock(Messaging::class);
        $messaging->shouldReceive('send')->once()->andReturnUsing(
            static function ($push) use (&$sent): array {
                $sent = $push->jsonSerialize();

                return ['name' => 'authored-push'];
            }
        );
        $this->app->instance(Messaging::class, $messaging);

        (new SendUserPushNotification($notification->id))->handle(
            app(StudentNotificationPresentationService::class)
        );

        self::assertNotNull($sent);
        self::assertSame($title, $sent['data']['title_ar']);
        self::assertSame($message, $sent['data']['message_ar']);
        self::assertSame($title, str_replace(["\u{2068}", "\u{2069}"], '', $sent['notification']['title']));
        self::assertSame($message, str_replace(["\u{2068}", "\u{2069}"], '', $sent['notification']['body']));
        if ($title === 'Grease Pencil') {
            self::assertSame("\u{2068}Grease Pencil\u{2069}", $sent['notification']['title']);
        }
        self::assertNotNull($notification->fresh()->push_sent_at);
    }

    private function user(string $email): User
    {
        $user = User::query()->create([
            'name' => 'Student',
            'email' => $email,
            'role' => 'client',
            'active' => true,
            'notifications_status' => true,
            'marketing_notifications_enabled' => true,
            'preferred_locale' => 'ar',
        ]);

        return $user->refresh();
    }

    /** @param array<string,mixed> $overrides */
    private function notification(User $user, string $key, array $overrides = []): StudentNotification
    {
        return StudentNotification::query()->create(array_merge([
            'user_id' => $user->id,
            'delivery_key' => $key,
            'notification_type' => 'service_notice',
            'title_ar' => 'عنوان',
            'title_en' => 'Title',
            'message_ar' => 'رسالة',
            'message_en' => 'Message',
            'is_read' => false,
        ], $overrides));
    }

    private function token(User $user, string $value): int
    {
        return (int) DB::table('user_device_tokens')->insertGetId([
            'user_id' => $user->id,
            'device_token' => $value,
            'device_type' => 'android',
            'device_os' => 'android',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function fakeUnregisteredResponseAfterRotation(
        int $tokenId,
        string $replacement
    ): void {
        $messaging = Mockery::mock(Messaging::class);
        $messaging->shouldReceive('send')->once()->andReturnUsing(
            function () use ($tokenId, $replacement): never {
                DB::table('user_device_tokens')->where('id', $tokenId)->update([
                    'device_token' => $replacement,
                    'updated_at' => now(),
                ]);
                throw new NotFound('The stale registration token is not registered.');
            }
        );
        $this->app->instance(Messaging::class, $messaging);
    }
}
