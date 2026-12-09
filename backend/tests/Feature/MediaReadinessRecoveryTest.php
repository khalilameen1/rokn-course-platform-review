<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Middleware\RequireAdminMfa;
use App\Jobs\ProbeLessonMedia;
use App\Filament\Pages\ProductOperations;
use Filament\Facades\Filament;
use Livewire\Livewire;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\LessonMediaState;
use App\Models\User;
use App\Services\BunnyDeliveryService;
use App\Services\BunnyService;
use App\Services\MediaHealthService;
use App\Services\MediaReconciliationService;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class MediaReadinessRecoveryTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('manualProbeOutcomes')]
    public function test_manual_video_probe_completes_the_same_reconciliation_required_by_publish(
        int $duration, bool $signed, bool $playable
    ): void
    {
        $administrator = new User;
        $administrator->forceFill([
            'name_ar' => 'مدير التشغيل',
            'email' => 'media-readiness@example.test',
            'role' => 'admin',
            'active' => true,
        ])->save();
        $course = new Course;
        $course->forceFill([
            'tenant_id' => 1,
            'name_ar' => 'كورس فيديو',
            'image' => 'legacy-cover.jpg',
            'is_coming_soon' => true,
            'authoring_version' => 1,
        ])->save();
        $guid = 'a3cc17a0-4b61-4e59-a4dc-947eabf36790';
        $lesson = Lesson::query()->create([
            'list_id' => $course->id,
            'title_ar' => 'المقطع',
            'video_source_type' => 'bunny',
            'bunny_video_id' => $guid,
        ]);

        $delivery = Mockery::mock(BunnyDeliveryService::class);
        $this->app->instance(BunnyDeliveryService::class, $delivery);
        $bunny = Mockery::mock(BunnyService::class);
        $bunny->shouldReceive('inspectRemoteVideo')->once()->with($guid)->andReturn([
            'state' => 'ok',
            'details' => [
                'guid' => $guid,
                'videoLibraryId' => 123,
                'status' => 4,
                'length' => $duration,
                'availableResolutions' => '720p,480p',
                'thumbnailFileName' => 'thumbnail.jpg',
            ],
            'http_status' => 200,
        ]);
        $delivery->shouldReceive('videoPlayback')->once()->with($guid)->andReturn($signed ? [
            'url' => 'https://media.example/playlist.m3u8',
        ] : null);
        Http::fake([
            'https://media.example/playlist.m3u8' => Http::response(
                "#EXTM3U\n#EXT-X-TARGETDURATION:6\n#EXTINF:6.0,\nsegments/0001.ts?token=signed%2Fvalue\n#EXT-X-ENDLIST\n",
                200
            ),
        ]);
        $reconciliation = new MediaReconciliationService(
            $bunny,
            new MediaHealthService($bunny),
            $delivery
        );
        $this->app->instance(MediaReconciliationService::class, $reconciliation);
        $this->withoutMiddleware(RequireAdminMfa::class);

        $this->actingAs($administrator, 'web');
        Filament::setCurrentPanel(Filament::getPanel('operations'));
        Livewire::test(ProductOperations::class)
            ->callAction('probe', ['lesson_id' => $lesson->id])
            ->assertHasNoActionErrors()
            ->assertNotified($playable ? 'الفيديو يعمل لكن توجد تفاصيل تحتاج مراجعة' : 'الفيديو غير متاح للمشاهدة الآن');

        $state = $lesson->mediaState()->firstOrFail();
        self::assertSame('ready', $state->status);
        self::assertSame($duration, (int) $state->duration_seconds);
        self::assertSame($playable, $lesson->fresh('mediaState')->hasReadyMediaState());
        self::assertNotNull($state->last_reconciled_at);
    }

    public static function manualProbeOutcomes(): array
    {
        return [
            'ready' => [75, true, true],
            'missing duration' => [0, true, false],
            'quarantined manifest' => [75, false, false],
        ];
    }

    public function test_probe_job_retries_when_bunny_is_ready_before_the_hls_document(): void
    {
        $course = new Course;
        $course->forceFill([
            'tenant_id' => 1,
            'name_ar' => 'كورس تجهيز متدرج',
            'image' => 'legacy-cover.jpg',
            'is_coming_soon' => true,
            'authoring_version' => 1,
        ])->save();
        $guid = 'a3cc17a0-4b61-4e59-a4dc-947eabf36792';
        $lesson = Lesson::query()->create([
            'list_id' => $course->id,
            'title_ar' => 'المقطع',
            'video_source_type' => 'bunny',
            'bunny_video_id' => $guid,
        ]);

        $delivery = Mockery::mock(BunnyDeliveryService::class);
        $this->app->instance(BunnyDeliveryService::class, $delivery);
        $bunny = Mockery::mock(BunnyService::class);
        $bunny->shouldReceive('inspectRemoteVideo')->once()->with($guid)->andReturn([
            'state' => 'ok',
            'details' => [
                'guid' => $guid,
                'videoLibraryId' => 123,
                'status' => 4,
                'length' => 30,
                'availableResolutions' => '720p,480p',
                'thumbnailFileName' => 'thumbnail.jpg',
            ],
            'http_status' => 200,
        ]);
        $delivery->shouldReceive('videoPlayback')->once()->with($guid)->andReturn([
            'url' => 'https://media.example/playlist.m3u8',
        ]);
        Http::fake([
            'https://media.example/playlist.m3u8' => Http::response('', 403),
        ]);
        $job = (new ProbeLessonMedia((int) $lesson->id, $guid))
            ->withFakeQueueInteractions();

        $job->handle(new MediaReconciliationService(
            $bunny,
            new MediaHealthService($bunny),
            $delivery
        ));

        $job->assertReleased(15);
        $state = $lesson->mediaState()->firstOrFail();
        self::assertSame('ready', $state->status);
        self::assertSame('attention', $state->integrity_status);
        self::assertContains(
            'manifest_http_error',
            collect($state->integrity_issues)->pluck('code')->all()
        );

        $readyDelivery = Mockery::mock(BunnyDeliveryService::class);
        $this->app->instance(BunnyDeliveryService::class, $readyDelivery);
        $readyBunny = Mockery::mock(BunnyService::class);
        $readyBunny->shouldReceive('inspectRemoteVideo')->once()->with($guid)->andReturn([
            'state' => 'ok',
            'details' => [
                'guid' => $guid,
                'videoLibraryId' => 123,
                'status' => 4,
                'length' => 30,
                'availableResolutions' => '720p,480p',
                'thumbnailFileName' => 'thumbnail.jpg',
            ],
            'http_status' => 200,
        ]);
        $readyDelivery->shouldReceive('videoPlayback')->once()->with($guid)->andReturn([
            'url' => 'https://media.example/ready-playlist.m3u8',
        ]);
        Http::fake([
            'https://media.example/ready-playlist.m3u8' => Http::response(
                "#EXTM3U\n#EXT-X-STREAM-INF:BANDWIDTH=800000\n720p/playlist.m3u8\n",
                200
            ),
        ]);
        $retry = (new ProbeLessonMedia((int) $lesson->id, $guid))
            ->withFakeQueueInteractions();

        $retry->handle(new MediaReconciliationService(
            $readyBunny,
            new MediaHealthService($readyBunny),
            $readyDelivery
        ));

        $retry->assertNotReleased();
        self::assertSame(
            'healthy',
            $lesson->mediaState()->firstOrFail()->integrity_status
        );
    }

    #[DataProvider('coursePublicationStates')]
    public function test_pending_recovery_redelivers_only_stale_recoverable_readiness(bool $draft): void
    {
        Bus::fake();
        $course = new Course;
        $course->forceFill([
            'tenant_id' => 1,
            'name_ar' => 'كورس استرداد الوسائط',
            'image' => 'legacy-cover.jpg',
            'is_coming_soon' => $draft,
            'authoring_version' => 1,
        ])->save();

        $makeLesson = function (
            string $guid,
            array $issues,
            ?string $lastError = null,
            int $ageMinutes = 0,
            string $status = 'ready'
        ) use ($course): Lesson {
            $lesson = Lesson::query()->create([
                'list_id' => $course->id,
                'title_ar' => 'مقطع استرداد',
                'video_source_type' => 'bunny',
                'bunny_video_id' => $guid,
            ]);
            LessonMediaState::query()->create([
                'lesson_id' => $lesson->id,
                'provider' => 'bunny',
                'provider_media_id' => $guid,
                'status' => $status,
                'protocol' => 'hls',
                'duration_seconds' => 30,
                'available_qualities' => ['auto'],
                'last_probe_at' => now()->subMinutes(11),
                'last_error_code' => $lastError,
                'integrity_status' => 'attention',
                'integrity_issues' => $issues,
                'last_reconciled_at' => now()->subMinutes(11),
            ]);
            if ($ageMinutes > 0) {
                DB::table('lessons')->where('id', $lesson->id)->update([
                    'updated_at' => now()->subMinutes($ageMinutes),
                ]);
            }

            return $lesson;
        };

        $transient = $makeLesson(
            'a3cc17a0-4b61-4e59-a4dc-947eabf36793',
            [['code' => 'manifest_http_error', 'severity' => 'attention']]
        );
        $coverOnly = $makeLesson(
            'a3cc17a0-4b61-4e59-a4dc-947eabf36794',
            [['code' => 'course_cover_missing', 'severity' => 'attention']]
        );
        $oldTransient = $makeLesson(
            'a3cc17a0-4b61-4e59-a4dc-947eabf36795',
            [['code' => 'manifest_http_error', 'severity' => 'attention']],
            null,
            120
        );
        $permanentProviderFailure = $makeLesson(
            'a3cc17a0-4b61-4e59-a4dc-947eabf36796',
            [['code' => 'provider_unreachable', 'severity' => 'attention']],
            'provider_auth_failed',
            0,
            'processing'
        );
        $liveReleasedRetry = $makeLesson(
            'a3cc17a0-4b61-4e59-a4dc-947eabf36797',
            [['code' => 'manifest_http_error', 'severity' => 'attention']]
        );
        $liveReleasedRetry->mediaState()->update([
            'last_probe_at' => now()->subMinutes(4),
            'last_reconciled_at' => now()->subMinutes(4),
        ]);
        $livePendingRetry = $makeLesson(
            'a3cc17a0-4b61-4e59-a4dc-947eabf36799',
            [['code' => 'provider_still_processing', 'severity' => 'attention']],
            null,
            0,
            'processing'
        );
        $livePendingRetry->mediaState()->update([
            'last_probe_at' => now()->subMinutes(4),
            'last_reconciled_at' => now()->subMinutes(4),
        ]);
        $healthy = $makeLesson(
            'a3cc17a0-4b61-4e59-a4dc-947eabf36781',
            [],
            null,
            120
        );
        $healthy->mediaState()->update(['integrity_status' => 'healthy']);
        $failed = $makeLesson(
            'a3cc17a0-4b61-4e59-a4dc-947eabf36782',
            [['code' => 'provider_encode_failed', 'severity' => 'quarantined']],
            'provider_encode_failed',
            120,
            'failed'
        );

        $this->artisan('media:recover-pending', [
            '--stale-minutes' => 2,
            '--readiness-window-minutes' => 90,
        ])->assertExitCode(0);

        Bus::assertDispatchedTimes(ProbeLessonMedia::class, $draft ? 2 : 1);
        Bus::assertDispatched(
            ProbeLessonMedia::class,
            fn (ProbeLessonMedia $job): bool => $job->lessonId === (int) $transient->id
        );
        if ($draft) {
            Bus::assertDispatched(
                ProbeLessonMedia::class,
                fn (ProbeLessonMedia $job): bool => $job->lessonId === (int) $oldTransient->id
            );
        } else {
            Bus::assertNotDispatched(
                ProbeLessonMedia::class,
                fn (ProbeLessonMedia $job): bool => $job->lessonId === (int) $oldTransient->id
            );
        }
        Bus::assertNotDispatched(
            ProbeLessonMedia::class,
            fn (ProbeLessonMedia $job): bool => in_array($job->lessonId, [
                (int) $coverOnly->id,
                (int) $permanentProviderFailure->id,
                (int) $liveReleasedRetry->id,
                (int) $livePendingRetry->id,
                (int) $healthy->id,
                (int) $failed->id,
            ], true)
        );
    }

    /** @return array<string, array{bool}> */
    public static function coursePublicationStates(): array
    {
        return ['draft' => [true], 'published' => [false]];
    }

    #[DataProvider('oldDraftReadinessProvider')]
    public function test_old_draft_media_is_recovered_until_bunny_and_hls_become_ready(
        string $status,
        ?string $issueCode,
        bool $hasReconciliation
    ): void {
        Bus::fake();
        $course = new Course;
        $course->forceFill([
            'tenant_id' => 1,
            'name_ar' => 'Long-running draft encoding',
            'image' => 'legacy-cover.jpg',
            'is_coming_soon' => true,
            'authoring_version' => 1,
        ])->save();
        $guid = 'a3cc17a0-4b61-4e59-a4dc-947eabf36780';
        $lesson = Lesson::query()->create([
            'list_id' => $course->id,
            'title_ar' => 'Delayed encoding',
            'video_source_type' => 'bunny',
            'bunny_video_id' => $guid,
        ]);
        LessonMediaState::query()->create([
            'lesson_id' => $lesson->id,
            'provider' => 'bunny',
            'provider_media_id' => $guid,
            'status' => $status,
            'protocol' => 'hls',
            'duration_seconds' => 0,
            'available_qualities' => ['auto'],
            'manifest' => ['status' => 2, 'encode_progress' => 0],
            'last_probe_at' => now()->subMinutes(11),
            'integrity_status' => $issueCode ? 'attention' : 'unknown',
            'integrity_issues' => $issueCode
                ? [['code' => $issueCode, 'severity' => 'attention']]
                : null,
            'last_reconciled_at' => $hasReconciliation ? now()->subMinutes(11) : null,
        ]);
        // Provider observations update the media state, not the lesson's age.
        DB::table('lessons')->where('id', $lesson->id)->update([
            'created_at' => now()->subDays(7),
            'updated_at' => now()->subDays(7),
        ]);

        // Use the scheduler's defaults, including the 90-minute window.
        $this->artisan('media:recover-pending')->assertExitCode(0);
        Bus::assertDispatchedTimes(ProbeLessonMedia::class, 1);
        $job = Bus::dispatched(ProbeLessonMedia::class)->sole();
        self::assertSame((int) $lesson->id, $job->lessonId);
        self::assertSame($guid, $job->expectedVideoGuid);

        $delivery = Mockery::mock(BunnyDeliveryService::class);
        $this->app->instance(BunnyDeliveryService::class, $delivery);
        $bunny = Mockery::mock(BunnyService::class);
        $bunny->shouldReceive('inspectRemoteVideo')->once()->with($guid)->andReturn([
            'state' => 'ok',
            'details' => [
                'guid' => $guid,
                'videoLibraryId' => 123,
                'status' => 4,
                'length' => 75,
                'availableResolutions' => '720p,480p',
                'thumbnailFileName' => 'thumbnail.jpg',
            ],
            'http_status' => 200,
        ]);
        $delivery->shouldReceive('videoPlayback')->once()->with($guid)->andReturn([
            'url' => 'https://media.example/late-playlist.m3u8',
        ]);
        Http::fake([
            'https://media.example/late-playlist.m3u8' => Http::response(
                "#EXTM3U\n#EXT-X-STREAM-INF:BANDWIDTH=800000\n720p/playlist.m3u8\n",
                200
            ),
        ]);
        $job->withFakeQueueInteractions()->handle(new MediaReconciliationService(
            $bunny,
            new MediaHealthService($bunny),
            $delivery
        ));

        $job->assertNotReleased();
        $state = $lesson->mediaState()->firstOrFail();
        self::assertSame('ready', $state->status);
        self::assertSame(75, $state->duration_seconds);
        self::assertSame('healthy', $state->integrity_status);
        self::assertNotNull($state->last_reconciled_at);
        self::assertTrue((bool) $course->fresh()->is_coming_soon);
    }

    /** @return array<string, array{string, ?string, bool}> */
    public static function oldDraftReadinessProvider(): array
    {
        return [
            'unknown draft' => ['unknown', null, false],
            'Bunny still encoding' => ['processing', 'provider_still_processing', true],
            'ready before first reconciliation' => ['ready', null, false],
            'ready before HLS propagated' => ['ready', 'manifest_http_error', true],
        ];
    }

    public function test_old_draft_recovery_preserves_batch_limit_and_skips_recent_probes(): void
    {
        Bus::fake();
        $course = Course::query()->forceCreate([
            'tenant_id' => 1,
            'name_ar' => 'Bounded draft recovery',
            'is_coming_soon' => true,
        ]);
        $lessons = collect([11, 4, 11])->map(function (int $probeAge, int $index) use ($course): Lesson {
            $guid = 'a3cc17a0-4b61-4e59-a4dc-947eabf3678'.$index;
            $lesson = Lesson::query()->create([
                'list_id' => $course->id,
                'title_ar' => 'Old draft '.$index,
                'video_source_type' => 'bunny',
                'bunny_video_id' => $guid,
                'created_at' => now()->subDays(7),
                'updated_at' => now()->subDays(7),
            ]);
            LessonMediaState::query()->create([
                'lesson_id' => $lesson->id,
                'provider' => 'bunny',
                'provider_media_id' => $guid,
                'status' => 'processing',
                'last_probe_at' => now()->subMinutes($probeAge),
            ]);

            return $lesson;
        });

        $this->artisan('media:recover-pending', ['--limit' => 1])->assertExitCode(0);
        Bus::assertDispatchedTimes(ProbeLessonMedia::class, 1);
        self::assertSame((int) $lessons[0]->id, Bus::dispatched(ProbeLessonMedia::class)->sole()->lessonId);

        // Once the oldest job probes, the next batch must advance past it
        // and the other actively retried lesson, even if it is still encoding.
        $lessons[0]->mediaState()->update(['last_probe_at' => now()]);
        Bus::fake();
        $this->artisan('media:recover-pending', ['--limit' => 1])->assertExitCode(0);
        Bus::assertDispatchedTimes(ProbeLessonMedia::class, 1);
        self::assertSame((int) $lessons[2]->id, Bus::dispatched(ProbeLessonMedia::class)->sole()->lessonId);
    }

    public function test_queued_unique_lock_blocks_recovery_then_crashed_worker_release_allows_it(): void
    {
        Bus::fake();
        $course = new Course;
        $course->forceFill([
            'tenant_id' => 1,
            'name_ar' => 'كورس استرداد عامل متوقف',
            'image' => 'legacy-cover.jpg',
            'is_coming_soon' => true,
            'authoring_version' => 1,
        ])->save();
        $guid = 'a3cc17a0-4b61-4e59-a4dc-947eabf36798';
        $lesson = Lesson::query()->create([
            'list_id' => $course->id,
            'title_ar' => 'مقطع عامل متوقف',
            'video_source_type' => 'bunny',
            'bunny_video_id' => $guid,
        ]);
        LessonMediaState::query()->create([
            'lesson_id' => $lesson->id,
            'provider' => 'bunny',
            'provider_media_id' => $guid,
            'status' => 'processing',
            'protocol' => 'hls',
            'duration_seconds' => null,
            'available_qualities' => ['auto'],
            'last_probe_at' => now()->subMinutes(11),
            'integrity_status' => 'unknown',
            'integrity_issues' => null,
            'last_reconciled_at' => null,
        ]);
        $job = new ProbeLessonMedia((int) $lesson->id, $guid);
        $lock = new UniqueLock(app(CacheRepository::class));

        self::assertTrue($lock->acquire($job));
        $this->artisan('media:recover-pending', [
            '--stale-minutes' => 2,
            '--readiness-window-minutes' => 90,
        ])->assertExitCode(0);
        Bus::assertNotDispatched(ProbeLessonMedia::class);

        // ShouldBeUniqueUntilProcessing releases here, before provider work.
        // A crash after this point must remain recoverable without waiting for
        // the one-hour enqueue coalescing TTL.
        $lock->release($job);

        $this->artisan('media:recover-pending', [
            '--stale-minutes' => 2,
            '--readiness-window-minutes' => 90,
        ])->assertExitCode(0);

        Bus::assertDispatched(
            ProbeLessonMedia::class,
            fn (ProbeLessonMedia $candidate): bool => $candidate->lessonId === (int) $lesson->id
        );
        self::assertFalse($lock->acquire($job));
        $lock->release($job);
    }

    #[DataProvider('validPlaylistProvider')]
    public function test_reconciliation_accepts_a_playable_hls_entry(string $playlist): void
    {
        [$result, $lesson] = $this->reconcilePlaylist($playlist);

        self::assertSame('ready', $result['playback_status']);
        self::assertSame('healthy', $result['integrity_status']);
        self::assertSame('healthy', $lesson->mediaState()->firstOrFail()->integrity_status);
    }

    /** @return array<string, array{string}> */
    public static function validPlaylistProvider(): array
    {
        return [
            'master playlist with signed relative variant' => [
                "#EXTM3U\r\n#EXT-X-VERSION:3\r\n#EXT-X-STREAM-INF:BANDWIDTH=800000,RESOLUTION=720x1280\r\n720p/playlist.m3u8?token=signed%2Fvalue&expires=123\r\n",
            ],
            'media playlist with signed relative segment' => [
                "#EXTM3U\n#EXT-X-TARGETDURATION:6\n#EXTINF:6.0,\nsegments/0001.ts?token=signed%2Fvalue\n#EXT-X-ENDLIST\n",
            ],
        ];
    }

    #[DataProvider('invalidPlaylistProvider')]
    public function test_reconciliation_rejects_a_non_playable_manifest(string $playlist): void
    {
        [$result, $lesson] = $this->reconcilePlaylist($playlist);

        self::assertSame('ready', $result['playback_status']);
        self::assertSame('attention', $result['integrity_status']);
        self::assertContains(
            'manifest_invalid',
            collect($result['issues'])->pluck('code')->all()
        );
        self::assertSame('attention', $lesson->mediaState()->firstOrFail()->integrity_status);
    }

    /** @return array<string, array{string}> */
    public static function invalidPlaylistProvider(): array
    {
        return [
            'empty encoding skeleton' => [
                "#EXTM3U\n#EXT-X-VERSION:3\n",
            ],
            'truncated master variant' => [
                "#EXTM3U\n#EXT-X-STREAM-INF:BANDWIDTH=800000\n",
            ],
            'truncated media segment' => [
                "#EXTM3U\n#EXTINF:6.0,\n#EXT-X-ENDLIST\n",
            ],
            'html error containing the token' => [
                '<!doctype html><html><body>#EXTM3U token=signed</body></html>',
            ],
        ];
    }

    /** @return array{array<string, mixed>, Lesson} */
    private function reconcilePlaylist(string $playlist): array
    {
        $course = new Course;
        $course->forceFill([
            'tenant_id' => 1,
            'name_ar' => 'كورس تحقق HLS',
            'image' => 'legacy-cover.jpg',
            'is_coming_soon' => true,
            'authoring_version' => 1,
        ])->save();
        $guid = 'a3cc17a0-4b61-4e59-a4dc-947eabf36791';
        $lesson = Lesson::query()->create([
            'list_id' => $course->id,
            'title_ar' => 'المقطع',
            'video_source_type' => 'bunny',
            'bunny_video_id' => $guid,
        ]);

        $delivery = Mockery::mock(BunnyDeliveryService::class);
        $this->app->instance(BunnyDeliveryService::class, $delivery);
        $bunny = Mockery::mock(BunnyService::class);
        $bunny->shouldReceive('inspectRemoteVideo')->once()->with($guid)->andReturn([
            'state' => 'ok',
            'details' => [
                'guid' => $guid,
                'videoLibraryId' => 123,
                'status' => 4,
                'length' => 75,
                'availableResolutions' => '720p,480p',
                'thumbnailFileName' => 'thumbnail.jpg',
            ],
            'http_status' => 200,
        ]);
        $delivery->shouldReceive('videoPlayback')->once()->with($guid)->andReturn([
            'url' => 'https://media.example/playlist.m3u8',
        ]);
        Http::fake([
            'https://media.example/playlist.m3u8' => Http::response($playlist, 200),
        ]);

        $result = (new MediaReconciliationService(
            $bunny,
            new MediaHealthService($bunny),
            $delivery
        ))->reconcileLesson($lesson, true, true);

        return [$result, $lesson];
    }
}
