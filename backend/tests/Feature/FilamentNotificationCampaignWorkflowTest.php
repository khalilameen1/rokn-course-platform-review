<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\NotificationCampaignResource;
use App\Filament\Resources\NotificationCampaignResource\Pages\CreateNotificationCampaign;
use App\Filament\Resources\NotificationCampaignResource\Pages\ListNotificationCampaigns;
use App\Filament\Resources\NotificationCampaignResource\Pages\ViewNotificationCampaign;
use App\Http\Middleware\RequireAdminMfa;
use App\Jobs\DeliverStudentNotificationChunk;
use App\Jobs\SendStudentNotification;
use App\Models\Course;
use App\Models\CourseModule;
use App\Models\CourseSection;
use App\Models\Lesson;
use App\Models\NotificationCampaign;
use App\Models\NotificationCampaignRecipient;
use App\Models\StudentNotification;
use App\Models\User;
use App\Services\AdminCourseLifecycleService;
use App\Services\OperationalRuntimeService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

final class FilamentNotificationCampaignWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::preventStrayRequests();
        $this->withoutMiddleware(RequireAdminMfa::class);
        $this->actingAs(User::query()->forceCreate(['name_ar' => 'المدير', 'role' => 'admin', 'active' => true]), 'web');
        Filament::setCurrentPanel(Filament::getPanel('operations'));
    }

    public function test_campaign_changes_notify_the_staff_list_only_after_commit(): void
    {
        config(['broadcasting.default' => 'pusher']);
        DB::beginTransaction();
        $this->campaign();
        DB::rollBack();
        Queue::assertNotPushed(\Illuminate\Broadcasting\BroadcastEvent::class);

        DB::transaction(fn () => $this->campaign());
        Queue::assertPushedOn('operations', \Illuminate\Broadcasting\BroadcastEvent::class, static fn ($job): bool =>
            $job->event instanceof \App\Events\DashboardListChanged
            && $job->event->broadcastOn()->name === 'private-dashboard.notifications'
            && $job->event->broadcastWith() === []);
    }

    public function test_private_list_channel_signs_for_authorized_staff_only(): void
    {
        config(['broadcasting.default' => 'pusher',
            'broadcasting.connections.pusher.key' => 'local-key',
            'broadcasting.connections.pusher.secret' => 'local-secret',
            'broadcasting.connections.pusher.app_id' => 'local-app',
            'broadcasting.connections.pusher.options.cluster' => 'eu']);
        require base_path('routes/channels.php');
        $request = ['channel_name' => 'private-dashboard.notifications', 'socket_id' => '1.2'];
        $this->postJson('/broadcasting/auth', $request)->assertOk()
            ->assertJsonPath('auth', 'local-key:'.hash_hmac('sha256', '1.2:private-dashboard.notifications', 'local-secret'));
        $student = User::query()->forceCreate(['name_ar' => 'طالب', 'role' => 'student', 'active' => true]);
        $this->withSession([\App\Auth\AdminSessionIdentity::SESSION_KEY => app(\App\Auth\AdminSessionIdentity::class)->fingerprint($student)])
            ->actingAs($student, 'web')->postJson('/broadcasting/auth', $request)->assertForbidden();
    }

    public function test_native_list_filters_literal_search_and_keeps_delivery_counts_in_the_read_projection(): void
    {
        $campaign = $this->campaign(['title_ar' => 'Design_100%', 'status' => NotificationCampaign::STATUS_FAILED]);
        $other = $this->campaign(['title_ar' => 'DesignX1000', 'status' => NotificationCampaign::STATUS_COMPLETED]);
        $student = User::query()->forceCreate(['name_ar' => 'طالب', 'role' => 'client', 'active' => true]);
        StudentNotification::query()->create(['user_id' => $student->id, 'delivery_key' => $campaign->delivery_key,
            'notification_type' => 'service_notice', 'title_ar' => 'عنوان', 'title_en' => 'Title', 'message_ar' => 'نص', 'message_en' => 'Body', 'is_read' => true,
            'push_attempted_at' => now(), 'push_sent_at' => now(), 'push_failed_at' => now()]);
        DB::enableQueryLog();
        $page = Livewire::test(ListNotificationCampaigns::class)->searchTable('_100%')->filterTable('status', NotificationCampaign::STATUS_FAILED)
            ->assertCanSeeTableRecords([$campaign])->assertCanNotSeeTableRecords([$other]);
        $record = $page->instance()->getTableRecords()->first();
        self::assertSame(1, $record->getAttribute('attempted_count'));
        self::assertSame(1, $record->getAttribute('provider_accepted_count'));
        self::assertSame(1, $record->getAttribute('read_count'));
        self::assertSame(0, $record->getAttribute('push_failed_count'));
        self::assertSame(1, $record->getAttribute('push_partial_count'));
        foreach (DB::getQueryLog() as $query) {
            self::assertDoesNotMatchRegularExpression('/^\s*(insert|update|delete|replace)\b/i', $query['query']);
        }
        DB::disableQueryLog();
        $this->get(route('admin.notifications.index'))->assertRedirect(NotificationCampaignResource::getUrl());
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_campaign_report_distinguishes_ineligible_push_from_failed_delivery(): void
    {
        Livewire::test(CreateNotificationCampaign::class)->fillForm([
            'title_ar' => 'تواصل مع الدعم', 'message_ar' => 'رسالة', 'audience' => 'all',
            'notification_kind' => 'service', 'confirm_send' => true, 'action_link' => '/contact',
        ])->call('create')->assertHasNoFormErrors();
        $campaign = NotificationCampaign::query()->sole();
        self::assertSame('rokn://contact', $campaign->link);
        foreach (['preference_disabled', 'no_registered_device', 'account_inactive', 'not_push_eligible',
            'token_unbound', 'delivery_window_expired', 'delivery_failed', null] as $code) {
            $student = User::query()->forceCreate(['name_ar' => 'طالب', 'role' => 'client', 'active' => true]);
            StudentNotification::query()->create([
                'user_id' => $student->id, 'delivery_key' => $campaign->delivery_key,
                'notification_type' => 'service_notice', 'title_ar' => 'عنوان', 'title_en' => 'Title',
                'message_ar' => 'نص', 'message_en' => 'Body', 'push_failed_at' => now(), 'push_failure_code' => $code,
            ]);
        }
        $list = Livewire::test(ListNotificationCampaigns::class)->assertSee('الدعم');
        self::assertSame(2, $list->instance()->getTableRecords()->getCollection()->sole()->push_failed_count);
        $runtime = app(OperationalRuntimeService::class)->snapshot()['notifications'];
        self::assertSame(1, $runtime['failed_pushes']);
        self::assertSame(1, $runtime['failed_pushes_affected']);
        Livewire::test(ViewNotificationCampaign::class, ['record' => $campaign->id])->assertSee('الدعم');
    }

    public function test_create_and_retry_share_the_staff_bulk_limit(): void
    {
        $this->travelTo(Carbon::parse('2026-12-08 12:00', 'Africa/Cairo'));
        $fields = ['title_ar' => 'عنوان', 'message_ar' => 'رسالة', 'audience' => 'all',
            'notification_kind' => 'service', 'confirm_send' => true];
        Livewire::test(CreateNotificationCampaign::class)->fillForm($fields)->call('create')->assertHasNoFormErrors();
        for ($i = 0; $i < 5; $i++) {
            $failed = $this->campaign(['status' => NotificationCampaign::STATUS_FAILED, 'failure_code' => 'queue_fixture']);
            Livewire::test(ViewNotificationCampaign::class, ['record' => $failed->id])->callAction('retry');
            self::assertSame(NotificationCampaign::STATUS_QUEUED, $failed->fresh()->status);
        }
        $blocked = $this->campaign(['status' => NotificationCampaign::STATUS_FAILED, 'failure_code' => 'queue_fixture']);
        Livewire::test(ListNotificationCampaigns::class)->callTableAction('retry', $blocked)->assertStatus(429);
        self::assertSame(NotificationCampaign::STATUS_FAILED, $blocked->fresh()->status);
        Livewire::test(CreateNotificationCampaign::class)->fillForm($fields)->call('create')->assertStatus(429);
        Queue::assertPushed(SendStudentNotification::class, 6);
        self::assertSame(7, NotificationCampaign::query()->count());
    }

    public function test_native_cancel_uses_the_existing_owner_and_never_cancels_a_partly_delivered_campaign(): void
    {
        $scheduled = $this->campaign(['status' => NotificationCampaign::STATUS_SCHEDULED, 'scheduled_at' => now()->addDay()]);
        $page = Livewire::test(ViewNotificationCampaign::class, ['record' => $scheduled->id])
            ->callAction('cancel')->assertNotified('أُلغيت الحملة ولن تُرسل');
        self::assertSame(NotificationCampaign::STATUS_CANCELLED, $scheduled->fresh()->status);
        $page->assertActionHidden('cancel')->assertSee('أُلغيت قبل الإرسال');
        $partial = $this->campaign(['status' => NotificationCampaign::STATUS_QUEUED]);
        NotificationCampaignRecipient::query()->create(['notification_campaign_id' => $partial->id, 'user_id' => auth('web')->id(), 'status' => 'inbox']);
        Livewire::test(ListNotificationCampaigns::class)->callTableAction('cancel', $partial)->assertNotified('تغيّرت حالة الحملة');
        self::assertSame(NotificationCampaign::STATUS_QUEUED, $partial->fresh()->status);
        Queue::assertNothingPushed();
    }

    public function test_retry_preserves_delivery_identity_and_dispatches_only_once(): void
    {
        $failed = $this->campaign(['status' => NotificationCampaign::STATUS_FAILED, 'failure_code' => 'queue_fixture']);
        Livewire::test(ListNotificationCampaigns::class)->callTableAction('retry', $failed)->assertNotified('أُعيدت الحملة إلى قائمة الإرسال');
        self::assertSame($failed->delivery_key, $failed->fresh()->delivery_key);
        self::assertSame(NotificationCampaign::STATUS_QUEUED, $failed->fresh()->status);
        Livewire::test(ListNotificationCampaigns::class)->assertTableActionHidden('retry', $failed->fresh());
        self::assertSame(NotificationCampaign::STATUS_QUEUED, $failed->fresh()->status);
        Queue::assertPushed(SendStudentNotification::class, 1);
    }

    public function test_stale_confirmation_cannot_cancel_an_already_started_distribution(): void
    {
        $campaign = $this->campaign(['status' => NotificationCampaign::STATUS_SCHEDULED]);
        $page = Livewire::test(ListNotificationCampaigns::class)->mountTableAction('cancel', $campaign);
        $campaign->update(['status' => NotificationCampaign::STATUS_DELIVERING, 'selection_cursor' => 3]);
        $page->callMountedTableAction();
        self::assertSame(NotificationCampaign::STATUS_DELIVERING, $campaign->fresh()->status);
        Queue::assertNothingPushed();
    }

    public function test_hiding_a_course_preserves_notifications_already_delivered_and_skips_the_rest(): void
    {
        $legacyFields = Schema::hasColumn('courses', 'tenant_id') ? ['tenant_id' => 1] : [];
        $course = Course::query()->forceCreate(['name_ar' => 'كورس تجريبي', 'authoring_version' => 1,
            'is_catalog_visible' => true, 'is_coming_soon' => false, ...$legacyFields]);
        $module = CourseModule::query()->create(['course_id' => $course->id, 'title_ar' => 'الوحدة الأولى', 'order' => 1]);
        $lesson = Lesson::query()->create(['list_id' => $course->id, 'title_ar' => 'الدرس', 'is_opened' => true]);
        CourseSection::query()->create(['course_id' => $course->id, 'module_id' => $module->id,
            'title_ar' => 'الدرس', 'sectionable_type' => Lesson::class, 'sectionable_id' => $lesson->id, 'order' => 1]);

        $learners = collect(['الطالب الأول', 'الطالب الثاني'])->map(fn (string $name): User => User::query()->forceCreate([
            'name_ar' => $name, 'email' => Str::uuid().'@rokn.test', 'role' => 'client', 'active' => true, 'marketing_notifications_enabled' => true,
        ]));
        $campaign = $this->campaign(['notification_type' => 'course_promotion', 'audience' => 'not_enrolled', 'course_id' => $course->id,
            'title_en' => 'Course announcement', 'message_en' => 'A new course is available']);
        $coordinator = new SendStudentNotification($campaign->delivery_key);
        $coordinator->handle();
        self::assertSame(2, $campaign->recipients()->count());
        (new DeliverStudentNotificationChunk([$learners[0]->id], $campaign->delivery_key))->handle();
        self::assertSame(1, $campaign->notifications()->count());
        self::assertSame(NotificationCampaign::STATUS_DELIVERING, $campaign->fresh()->status);

        app(AdminCourseLifecycleService::class)->archive($course, 1);
        $coordinator->handle();
        $pending = new DeliverStudentNotificationChunk([$learners[1]->id], $campaign->delivery_key);
        $pending->handle();
        $pending->failed(new \RuntimeException('A previously queued chunk failed after the course was withdrawn'));

        $campaign->refresh();
        self::assertSame(NotificationCampaign::STATUS_COMPLETED, $campaign->status);
        self::assertSame(2, $campaign->recipients_count);
        self::assertSame(1, $campaign->inbox_count);
        self::assertSame(1, $campaign->skipped_count);
        self::assertSame(2, $campaign->resolved_count);
        self::assertSame('course_withdrawn_before_delivery', $campaign->failure_code);
        self::assertSame($learners[0]->id, (int) $campaign->notifications()->sole()->user_id);
        self::assertSame(NotificationCampaignRecipient::STATUS_SKIPPED, $campaign->recipients()->where('user_id', $learners[1]->id)->sole()->status);
        Livewire::test(ViewNotificationCampaign::class, ['record' => $campaign->id])->assertSee('توقّف الإرسال — الكورس غير متاح');
        Http::assertNothingSent();
    }

    public function test_details_escape_the_copy_and_do_not_expose_provider_internal_failure_codes(): void
    {
        $campaign = $this->campaign(['title_ar' => '<script>bad()</script>', 'status' => NotificationCampaign::STATUS_FAILED,
            'message_ar' => 'النص الكامل للحملة', 'failure_code' => 'chunk_private_provider_trace', 'link' => 'rokn://course/123']);
        Livewire::test(ViewNotificationCampaign::class, ['record' => $campaign->id])->assertSee('النص الكامل للحملة')
            ->assertSee('توقف توزيع الحملة قبل اكتماله')->assertSee('الكورس')->assertDontSee('chunk_private_provider_trace')
            ->assertDontSeeHtml('<script>bad()</script>');
        $this->actingAs(User::query()->forceCreate(['name_ar' => 'محرر', 'role' => 'moderator', 'active' => true]), 'web');
        Livewire::test(ListNotificationCampaigns::class)->assertForbidden();
        Livewire::test(ViewNotificationCampaign::class, ['record' => $campaign->id])->assertForbidden();
        self::assertFalse(NotificationCampaignResource::allows('retry'));
    }

    private function campaign(array $overrides = []): NotificationCampaign
    {
        return NotificationCampaign::query()->create(['delivery_key' => 'native-'.Str::uuid(), 'notification_type' => 'service_notice',
            'audience' => 'all', 'title_ar' => 'حملة الاختبار', 'message_ar' => 'نص الإشعار', 'user_ids' => [], 'exclude_user_ids' => [],
            'status' => NotificationCampaign::STATUS_QUEUED, ...$overrides]);
    }
}
