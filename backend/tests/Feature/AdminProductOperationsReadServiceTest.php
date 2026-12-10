<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Controllers\Admin\ProductOperationsController;
use App\Jobs\RecordQueueHeartbeat;
use App\Models\ClientEvent;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\LessonMediaState;
use App\Models\OperationalIncident;
use App\Models\PlaybackSession;
use App\Models\ProductFeatureFlag;
use App\Models\User;
use App\Services\AdminProductOperationsReadService;
use App\Services\CoursePlanAuthoringService;
use App\Services\CoursePublishingService;
use App\Services\MediaReconciliationService;
use App\Services\OutboxService;
use App\Services\RecoveryEvidenceService;
use App\Settings\SiteSettings;
use App\Settings\SocialProfileSettings;
use App\Support\BusinessClock;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

final class AdminProductOperationsReadServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        Http::preventStrayRequests();
        $this->freezeTime();
        foreach ([ProductOperationsController::class, OutboxService::class,
            MediaReconciliationService::class, CoursePublishingService::class] as $writer) {
            $this->app->bind($writer, static function (): never {
                throw new \LogicException('An operations report must not resolve command owners.');
            });
        }
    }

    public function test_report_is_request_free_read_only_and_does_not_reconcile_incidents_or_dispatch_work(): void
    {
        $incident = OperationalIncident::query()->create([
            'code' => 'test-existing-incident', 'category' => 'queue', 'severity' => 'critical',
            'status' => 'open', 'summary' => 'Existing unresolved incident',
            'first_seen_at' => now()->subHour(), 'last_seen_at' => now()->subHour(),
        ]);
        $warning = OperationalIncident::query()->create([
            'code' => 'older-warning', 'category' => 'queue', 'severity' => 'warning',
            'status' => 'open', 'summary' => 'Older warning',
            'first_seen_at' => now()->subHours(2), 'last_seen_at' => now(),
        ]);
        $flag = ProductFeatureFlag::query()->create([
            'key' => 'checkout', 'enabled' => false, 'rollout_percentage' => 0,
            'owner' => 'operations', 'reason' => 'Keep checkout closed',
        ]);
        $incidentBefore = $incident->fresh()->getAttributes();
        $flagBefore = $flag->fresh()->getAttributes();
        DB::enableQueryLog();
        DB::flushQueryLog();
        $report = app(AdminProductOperationsReadService::class)->report();
        $writes = array_filter(DB::getQueryLog(), static fn (array $query): bool => preg_match('/^\s*(insert|update|delete|replace|create|alter|drop)\b/i', $query['query']) === 1);
        DB::disableQueryLog();
        self::assertSame([], $writes);
        self::assertSame($incidentBefore, $incident->fresh()->getAttributes());
        self::assertSame($flagBefore, $flag->fresh()->getAttributes());
        self::assertSame([$incident->id, $warning->id], $report['operationalIncidents']->modelKeys());
        self::assertFalse($report['featureFlags']['checkout']['enabled']);
        self::assertSame('Keep checkout closed', $report['featureFlags']['checkout']['reason']);
        self::assertEqualsCanonicalizing([
            'settings', 'readiness', 'counts', 'finance', 'capabilityReport', 'mediaAttention',
            'playbackOperations', 'mediaReconcileStatus', 'backupReadiness', 'featureFlags',
            'financialAnomalies', 'paymentChannelReport', 'storeNotificationReviews', 'providerEvidence',
            'runtime', 'operationalIncidents', 'runtimeHeartbeatFailures', 'launchReady', 'launchChecks',
            'mobileReleaseCapability', 'recentClientFailures', 'clientFailuresLastDay',
        ], array_keys($report));
        Bus::assertNothingDispatched();
        Http::assertNothingSent();
    }

    public function test_primary_course_readiness_counts_the_public_home_hero(): void
    {
        $hidden = $this->course();
        $hidden->forceFill(['is_catalog_visible' => false, 'is_main_course' => true])->save();
        $report = app(AdminProductOperationsReadService::class);
        self::assertFalse($report->report()['readiness']['hero']);

        $hero = $this->course();
        $hero->forceFill([
            'is_main_course' => true, 'is_coming_soon' => false, 'is_catalog_visible' => true,
            'description_ar' => 'وصف الكورس الرئيسي', 'image' => 'courses/main-cover.jpg', 'price' => 100,
        ])->save();
        $module = $hero->modules()->create(['title_ar' => 'الوحدة', 'order' => 1]);
        $lesson = Lesson::query()->create(['list_id' => $hero->id, 'title_ar' => 'الدرس']);
        $hero->sections()->create([
            'module_id' => $module->id, 'title' => 'الدرس', 'section_type' => 'lesson',
            'sectionable_type' => Lesson::class, 'sectionable_id' => $lesson->id, 'order' => 1,
        ]);
        app(CoursePlanAuthoringService::class)->createDefaults($hero);

        self::assertTrue($report->report()['readiness']['hero']);
        // The report is already checked with writer resolution blocked.
        $this->app->bind(OutboxService::class);
        $page = $this->getJson('/api/v1/courses/list')->assertOk();
        self::assertSame([$hero->id], collect($page->json('data.courses'))->where('is_main_course', true)->pluck('id')->all());
    }

    public function test_support_readiness_follows_a_usable_public_contact(): void
    {
        $site = new SiteSettings;
        $profiles = new SocialProfileSettings;
        $site->fill(['support_whatsapp_url' => 'https://example.test/old-contact'])->save();
        $report = app(AdminProductOperationsReadService::class);
        self::assertFalse($report->report()['readiness']['support']);
        $this->getJson('/api/v1/content/pages/contact')->assertOk()->assertJsonPath('data.contact.whatsapp', null);

        $profiles->fill(['whatsapp_url' => '+201012345678'])->save();
        $this->getJson('/api/v1/content/pages/contact')->assertOk()
            ->assertJsonPath('data.contact.whatsapp', 'https://wa.me/201012345678');
        $this->get('/contact')->assertOk()->assertSee('https://wa.me/201012345678');
        self::assertTrue($report->report()['readiness']['support']);

        $site->fill(['support_whatsapp_url' => '+201000000000'])->save();
        $this->getJson('/api/v1/content/pages/contact')->assertOk()
            ->assertJsonPath('data.contact.whatsapp', 'https://wa.me/201000000000');
        $this->get('/contact')->assertOk()->assertSee('https://wa.me/201000000000');
        self::assertTrue($report->report()['readiness']['support']);
    }

    public function test_operations_report_shares_one_signed_recovery_snapshot(): void
    {
        $diskName = 'operations-evidence-test';
        $disk = Storage::fake($diskName);
        config([
            "filesystems.disks.{$diskName}" => ['driver' => 'local'],
            'operations.recovery_evidence_disk' => $diskName,
            'operations.backup_evidence_path' => 'backup.json',
            'operations.recovery_evidence_path' => 'restore.json',
            'operations.recovery_evidence_signing_key' => str_repeat('fixture-signing-key-', 3),
        ]);
        $evidence = app(RecoveryEvidenceService::class);
        $evidence->write('backup.json', [
            'snapshot_at' => now()->toIso8601String(), 'provider' => 'recorded-provider',
        ]);
        $signedSnapshot = $disk->get('backup.json');
        $evidence->write('backup.json', [
            'snapshot_at' => now()->subDays(14)->toIso8601String(), 'provider' => 'replaced-provider',
        ]);
        $evidence->write('restore.json', ['verified_at' => now()->toIso8601String()]);

        $backupReads = 0;
        $observedDisk = $this->createStub(FilesystemAdapter::class);
        $observedDisk->method('exists')->willReturnCallback($disk->exists(...));
        $observedDisk->method('get')
            ->willReturnCallback(function (string $path) use (&$backupReads, $signedSnapshot, $disk): ?string {
                return $path === 'backup.json' && ++$backupReads === 1
                    ? $signedSnapshot
                    : $disk->get($path);
            });
        Storage::set($diskName, $observedDisk);
        try {
            $report = app(AdminProductOperationsReadService::class)->report();
        } finally {
            Storage::set($diskName, $disk);
        }

        self::assertTrue($report['capabilityReport']['capabilities']['recovery']['checks']['backup_recent']);
        self::assertTrue($report['backupReadiness']['checks']['backup_recent']);
        self::assertSame('recorded-provider', $report['backupReadiness']['provider']);
        self::assertSame(1, $backupReads);
    }

    public function test_launch_and_dashboard_agree_on_the_default_queue_heartbeat(): void
    {
        config([
            'queue.default' => 'database',
            'queue.connections.database.queue' => 'default',
            'operations.queue_heartbeat_required_queues' => ['default', 'notifications'],
            'operations.queue_heartbeat_max_age_seconds' => 180,
        ]);
        Cache::put(RecordQueueHeartbeat::legacyCacheKey(), now()->toIso8601String(), 600);
        $reader = app(AdminProductOperationsReadService::class);
        $legacy = $reader->report();
        self::assertTrue($legacy['capabilityReport']['capabilities']['queue']['queues']['default']['ready']);
        self::assertTrue($legacy['runtime']['queues']['default']['healthy']);
        self::assertFalse($legacy['capabilityReport']['capabilities']['queue']['queues']['notifications']['ready']);
        self::assertFalse($legacy['runtime']['queues']['notifications']['healthy']);

        Cache::put(RecordQueueHeartbeat::cacheKey('default'), now()->subMinutes(10)->toIso8601String(), 600);
        $current = $reader->report();
        self::assertFalse($current['capabilityReport']['capabilities']['queue']['queues']['default']['ready']);
        self::assertFalse($current['runtime']['queues']['default']['healthy']);
    }

    public function test_course_table_reads_only_requested_rows_and_searches_both_names_literally(): void
    {
        $hero = $this->course();
        $hero->forceFill(['is_main_course' => true, 'name_ar' => 'تصميم', 'name_en' => 'Studio 50%_'])->save();
        $older = $this->course();
        $newer = $this->course();
        $reader = app(AdminProductOperationsReadService::class);
        $hydrated = [];
        Course::retrieved(static function (Course $course) use (&$hydrated): void {
            $hydrated[] = $course->id;
        });

        $first = $reader->coursePage(null, 1, 2);
        $this->assertSame([$hero->id, $newer->id], $hydrated);
        $this->assertSame(3, $first->total());
        $this->assertSame([$older->id], $reader->coursePage(null, 2, 2)->getCollection()->pluck('id')->all());
        $this->assertSame([$hero->id], $reader->coursePage('ميم stu', 1, 2)->getCollection()->pluck('id')->all());
        $this->assertSame(1, $reader->coursePage('%_', 1, 2)->total());
        $this->assertSame(0, $reader->coursePage('o_', 1, 2)->total());
        $this->assertSame(3, $reader->report()['counts']['courses']);
    }

    public function test_media_report_distinguishes_playable_metadata_warnings_from_blocking_failures(): void
    {
        $course = $this->course();
        $normal = $this->lesson($course, 'Normal');
        $metadata = $this->lesson($course, 'Metadata warning', [
            'integrity_status' => 'attention',
            'integrity_issues' => [['code' => 'course_cover_missing']],
        ]);
        $blocking = $this->lesson($course, 'Broken manifest', [
            'integrity_status' => 'attention',
            'integrity_issues' => [['code' => 'manifest_invalid'], ['code' => 'manifest_invalid']],
        ]);
        $stale = $this->lesson($course, 'Stale generation', ['provider_media_id' => (string) Str::uuid()]);
        $processing = $this->lesson($course, 'Processing', ['status' => 'processing', 'last_reconciled_at' => null]);
        $quarantined = $this->lesson($course, 'Quarantined', ['quarantined_at' => now()]);
        $unconfigured = Lesson::query()->create(['list_id' => $course->id, 'title_ar' => 'No secure source']);
        $statesBefore = DB::table('lesson_media_states')->orderBy('id')->get()->toJson();

        $report = app(AdminProductOperationsReadService::class)->report();

        self::assertSame(2, $report['counts']['media_ready']);
        self::assertSame(6, $report['counts']['media_attention']);
        $attention = $report['mediaAttention']->keyBy('id');
        self::assertFalse($attention->has($normal->id));
        self::assertSame('ready', $attention[$metadata->id]->operations_playback_status);
        self::assertSame(['غلاف الكورس غير مكتمل'], $attention[$metadata->id]->operations_attention_reasons);
        self::assertSame('not_ready', $attention[$blocking->id]->operations_playback_status);
        self::assertSame(['ملف تشغيل الفيديو غير صالح'], $attention[$blocking->id]->operations_attention_reasons);
        self::assertSame('not_ready', $attention[$stale->id]->operations_playback_status);
        self::assertSame('processing', $attention[$processing->id]->operations_playback_status);
        self::assertSame('quarantined', $attention[$quarantined->id]->operations_playback_status);
        self::assertSame('misconfigured', $attention[$unconfigured->id]->operations_playback_status);
        self::assertSame($statesBefore, DB::table('lesson_media_states')->orderBy('id')->get()->toJson());
        Bus::assertNothingDispatched();
    }

    public function test_certificate_counts_do_not_treat_revoked_or_pending_images_as_issued(): void
    {
        $course = $this->course();
        foreach ([
            ['active', 'certificates/issued.png', null],
            ['active', 'pending', null],
            ['revoked', 'certificates/revoked.png', now()],
            ['active', 'pending', now()],
        ] as $index => [$status, $path, $revokedAt]) {
            $user = User::query()->forceCreate(['name' => 'Learner '.$index,
                'email' => 'operations-'.$index.'@example.test', 'role' => 'client']);
            DB::table('certificates')->insert([
                'user_id' => $user->id, 'course_id' => $course->id, 'image_path' => $path,
                'generated_at' => now(), 'status' => $status, 'revoked_at' => $revokedAt,
            ]);
        }
        $before = DB::table('certificates')->orderBy('id')->get()->toJson();
        $report = app(AdminProductOperationsReadService::class)->report();
        self::assertSame(1, $report['counts']['certificates']);
        self::assertSame(1, $report['counts']['certificates_pending']);
        self::assertSame(2, $report['counts']['certificates_revoked']);
        self::assertSame($before, DB::table('certificates')->orderBy('id')->get()->toJson());
        Bus::assertNothingDispatched();
    }

    public function test_today_playback_count_uses_the_business_day_with_an_exclusive_end(): void
    {
        config(['learner_contracts.business_calendar.timezone' => 'Africa/Cairo']);
        $this->travelTo(Carbon::parse('2026-09-25 12:00:00', 'UTC'));
        [$start, $end] = BusinessClock::localDayRangeUtc('2026-09-25');
        $lesson = $this->lesson($this->course(), 'Day boundary');
        $user = User::query()->forceCreate(['name' => 'Viewer', 'email' => 'viewer@example.test', 'role' => 'client']);
        foreach ([$start->subSecond(), $start, $end->subSecond(), $end] as $at) {
            PlaybackSession::query()->create([
                'id' => (string) Str::uuid(), 'user_id' => $user->id, 'lesson_id' => $lesson->id,
                'started_at' => $at, 'last_heartbeat_at' => $at,
            ]);
        }
        $report = app(AdminProductOperationsReadService::class)->report();
        self::assertSame(2, $report['counts']['playback_sessions_today']);
        self::assertSame(4, PlaybackSession::query()->count());
    }

    public function test_failure_list_and_daily_count_use_the_same_classification_without_losing_the_owner(): void
    {
        app()->setLocale('ar');
        $user = User::query()->forceCreate(['name' => 'Learner', 'name_ar' => 'اسم العمليات', 'email' => 'learner@example.test', 'role' => 'client']);
        $errors = [];
        for ($index = 1; $index <= 21; $index++) {
            $errors[] = ClientEvent::query()->create([
                'client_event_id' => (string) Str::uuid(), 'event_name' => 'video_failure', 'severity' => 'error',
                'platform' => 'android', 'user_id' => $user->id, 'occurred_at' => now()->subMinutes($index), 'received_at' => now(),
            ])->id;
        }
        $fatal = ClientEvent::query()->create([
            'client_event_id' => (string) Str::uuid(), 'event_name' => 'app_crash', 'severity' => 'fatal',
            'platform' => 'android', 'occurred_at' => now(), 'received_at' => now(),
        ]);
        foreach (['info', 'warning', 'fatal'] as $severity) {
            ClientEvent::query()->create([
                'client_event_id' => (string) Str::uuid(), 'event_name' => 'client_error', 'severity' => $severity,
                'platform' => 'android', 'occurred_at' => $severity === 'fatal' ? now()->subDays(2) : now(), 'received_at' => now(),
            ]);
        }
        $report = app(AdminProductOperationsReadService::class)->report();
        self::assertSame(22, $report['clientFailuresLastDay']);
        self::assertSame([$fatal->id, ...array_slice($errors, 0, 19)], $report['recentClientFailures']->modelKeys());
        self::assertNull($report['recentClientFailures']->first()->user);
        self::assertSame('learner@example.test', $report['recentClientFailures']->get(1)->user->email);
        self::assertSame('اسم العمليات', $report['recentClientFailures']->get(1)->user->name);
        self::assertSame(23, ClientEvent::query()->failures()->count());
    }

    private function course(): Course
    {
        return Course::query()->forceCreate(['tenant_id' => 1, 'name_ar' => 'Operations fixture',
            'is_coming_soon' => true, 'authoring_version' => 1]);
    }

    private function lesson(Course $course, string $title, array $state = []): Lesson
    {
        $guid = (string) Str::uuid();
        $lesson = Lesson::query()->create(['list_id' => $course->id, 'title_ar' => $title,
            'video_source_type' => 'bunny', 'bunny_video_id' => $guid]);
        LessonMediaState::query()->create(array_replace([
            'lesson_id' => $lesson->id, 'provider' => 'bunny', 'provider_media_id' => $guid,
            'status' => 'ready', 'protocol' => 'hls', 'duration_seconds' => 75,
            'available_qualities' => ['auto', '720p'], 'integrity_status' => 'healthy',
            'last_probe_at' => now(), 'last_reconciled_at' => now(),
        ], $state));

        return $lesson;
    }
}
