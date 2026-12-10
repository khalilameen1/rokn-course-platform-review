<?php

declare(strict_types=1);

namespace Tests\Feature\API;

use App\Models\Course;
use App\Models\Lesson;
use App\Models\PlaybackSession;
use App\Services\BunnyDeliveryService;
use App\Services\CourseCompletionService;
use App\Services\LearningEvidenceService;
use App\Services\PlaybackManifestService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\RecordsRowLocks;

/** Learner write paths take the user, then the shared course, then other rows. */
final class LearnerLockOrderTest extends ApiTestCase
{
    use RecordsRowLocks;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->travelTo(CarbonImmutable::parse('2026-10-04 12:00:00', 'UTC'));
    }

    public function test_manifest_locks_the_learner_first_and_shares_course_and_media_rows(): void
    {
        (require database_path('migrations/2026_08_11_020000_add_integrity_state_to_lesson_media_states.php'))->up();
        DB::table('lessons')->where('id', 10)->update([
            'video_source_type' => 'bunny',
            'bunny_video_id' => 'video-guid-10',
        ]);
        DB::table('lesson_media_states')->insert([
            'lesson_id' => 10,
            'provider' => 'bunny',
            'provider_media_id' => 'video-guid-10',
            'status' => 'ready',
            'integrity_status' => 'healthy',
            'last_reconciled_at' => now(),
            'duration_seconds' => 25,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $delivery = Mockery::mock(BunnyDeliveryService::class);
        $delivery->shouldReceive('videoPlayback')->andReturn([
            'url' => 'https://vz-test.b-cdn.net/video-guid-10/playlist.m3u8?token=signed',
            'expires_at' => now()->addHour()->toIso8601String(),
        ]);
        $this->app->instance(BunnyDeliveryService::class, $delivery);

        $manifest = null;
        $locks = $this->recordLocks(function () use (&$manifest): void {
            $manifest = app(PlaybackManifestService::class)
                ->issue($this->user, Lesson::query()->findOrFail(10));
        });

        self::assertSame(
            ['users:update', 'courses:shared', 'lesson_media_states:shared'],
            $locks
        );
        self::assertSame(1, PlaybackSession::query()->count());
        self::assertSame(
            PlaybackSession::query()->value('id'),
            $manifest['playback_session_id']
        );

        $session = PlaybackSession::query()->firstOrFail();
        $session->forceFill(['started_at' => now()->subHours(12)])->save();
        $renewed = app(PlaybackManifestService::class)->issue(
            $this->user,
            Lesson::query()->findOrFail(10),
            ['playback_session_id' => $session->id]
        );
        self::assertSame($session->id, $renewed['playback_session_id']);
        self::assertNull($session->fresh()->ended_at);

        $session->forceFill(['started_at' => now()->subHours(12)->subSecond()])->save();
        $replacement = app(PlaybackManifestService::class)->issue(
            $this->user,
            Lesson::query()->findOrFail(10),
            ['playback_session_id' => $session->id]
        );
        self::assertNotSame($session->id, $replacement['playback_session_id']);
        self::assertSame('session_expired', $session->fresh()->end_reason);
    }

    public function test_manifest_sideloads_the_reconciled_caption_tracks(): void
    {
        (require database_path('migrations/2026_08_11_020000_add_integrity_state_to_lesson_media_states.php'))->up();
        DB::table('lessons')->where('id', 10)->update([
            'video_source_type' => 'bunny',
            'bunny_video_id' => 'video-guid-10',
        ]);
        DB::table('lesson_media_states')->insert([
            'lesson_id' => 10,
            'provider' => 'bunny',
            'provider_media_id' => 'video-guid-10',
            'status' => 'ready',
            'integrity_status' => 'healthy',
            'last_reconciled_at' => now(),
            'duration_seconds' => 25,
            'manifest' => json_encode(['captions' => [['language' => 'ar', 'label' => '']]]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $delivery = Mockery::mock(BunnyDeliveryService::class);
        $delivery->shouldReceive('videoPlayback')->andReturn([
            'url' => 'https://vz-test.b-cdn.net/video-guid-10/playlist.m3u8?token=signed',
            'expires_at' => now()->addHour()->toIso8601String(),
        ]);
        $delivery->shouldReceive('videoCaption')->once()
            ->with('video-guid-10', 'ar', now()->addHour()->getTimestamp())
            ->andReturn(['url' => 'https://vz-test.b-cdn.net/video-guid-10/captions/ar.vtt?token=signed']);
        $this->app->instance(BunnyDeliveryService::class, $delivery);

        $manifest = app(PlaybackManifestService::class)->issue($this->user, Lesson::query()->findOrFail(10));

        self::assertSame([[
            'url' => 'https://vz-test.b-cdn.net/video-guid-10/captions/ar.vtt?token=signed',
            'language' => 'ar',
            'label' => 'العربية',
            'kind' => 'captions',
        ]], $manifest['caption_tracks']);
    }

    public function test_first_completion_locks_learner_before_sharing_the_course(): void
    {
        $session = $this->enrolledTwoLessonCourse();
        $this->watchUntilEligible($session);

        $response = null;
        $locks = $this->recordLocks(function () use ($session, &$response): void {
            $response = $this->sample($session, 3, 20);
        });

        $response->assertOk()->assertJsonPath(
            'data.section_completion.message',
            'Section marked as completed successfully'
        );
        $courseLocks = array_values(array_filter(
            $locks,
            fn (string $lock): bool => str_starts_with($lock, 'courses:')
        ));
        self::assertSame(['courses:shared'], $courseLocks);
        $courseLock = array_search('courses:shared', $locks, true);
        $completionUserLock = array_keys($locks, 'users:update', true);
        // The heartbeat transaction locks the learner, then completion locks
        // the learner again before it shares the course row.
        self::assertCount(2, array_filter(
            $completionUserLock,
            fn (int $index): bool => $index < $courseLock
        ));
    }

    public function test_rewatch_heartbeat_of_a_completed_section_takes_no_completion_locks(): void
    {
        $session = $this->enrolledTwoLessonCourse();
        $this->watchUntilEligible($session);
        $this->sample($session, 3, 20)->assertOk()->assertJsonPath(
            'data.section_completion.message',
            'Section marked as completed successfully'
        );
        $this->travel(5)->seconds();

        $response = null;
        $locks = $this->recordLocks(function () use ($session, &$response): void {
            $response = $this->sample($session, 4, 25);
        });

        $response->assertOk()
            ->assertJsonPath('data.section_completion.success', true)
            ->assertJsonPath('data.section_completion.message', 'Section already completed')
            ->assertJsonPath('data.section_completion.data.section.id', $this->sectionId)
            ->assertJsonPath('data.section_completion.data.section.is_completed', true)
            ->assertJsonPath('data.section_completion.data.course_progress.is_completed', false);
        // Playback and resume each lock the learner. The resume lock guards
        // against an in-flight heartbeat restoring recently cleared history.
        self::assertSame(2, count(array_keys($locks, 'users:update', true)));
        self::assertSame([], array_values(array_filter(
            $locks,
            fn (string $lock): bool => str_starts_with($lock, 'courses:')
        )));
    }

    public function test_lock_free_already_completed_answer_matches_the_locked_path(): void
    {
        $session = $this->enrolledTwoLessonCourse();
        $this->watchUntilEligible($session);
        $this->sample($session, 3, 20)->assertOk();
        $service = app(CourseCompletionService::class);

        $fast = $service->complete($this->user, $this->courseId, $this->sectionId);
        $locked = DB::transaction(function () use ($service): array {
            $course = Course::query()->whereKey($this->courseId)->sharedLock()->firstOrFail();
            $method = new \ReflectionMethod($service, 'completeWithinCourseLock');

            return $method->invoke($service, $this->user, $course, $this->sectionId);
        });

        self::assertSame('Section already completed', $fast['message']);
        self::assertEquals($locked, $fast);
    }

    public function test_course_completion_never_upgrades_a_shared_course_lock(): void
    {
        DB::table('course_enrollments')->insert([
            'user_id' => $this->user->id,
            'course_id' => $this->courseId,
            'is_active' => true,
            'enrolled_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('lesson_media_states')->insert([
            'lesson_id' => 10,
            'provider' => 'bunny',
            'status' => 'ready',
            'duration_seconds' => 25,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $session = $this->playbackSession(10, $this->sectionId);
        $this->watchUntilEligible($session);

        $response = null;
        $locks = $this->recordLocks(function () use ($session, &$response): void {
            $response = $this->sample($session, 3, 20);
        });
        $response->assertOk()
            ->assertJsonPath('data.section_completion.data.course_progress.is_completed', true);
        self::assertNotContains('courses:update', $locks);
        self::assertSame(['courses:shared', 'courses:shared'], array_values(array_filter(
            $locks,
            fn (string $lock): bool => str_starts_with($lock, 'courses:')
        )));
        self::assertNotNull(DB::table('course_enrollments')
            ->where('user_id', $this->user->id)
            ->value('completed_curriculum_revision'));

        // A completed course still has an achievement to (idempotently)
        // record, so the explicit call keeps the learner-then-course locks.
        $again = $this->recordLocks(fn () => app(CourseCompletionService::class)
            ->complete($this->user, $this->courseId, $this->sectionId));
        self::assertSame('users:update', $again[0]);
        self::assertSame('courses:shared', $again[1]);
        self::assertNotContains('courses:update', $again);
    }

    public function test_heartbeat_locks_the_learner_then_its_session_then_the_resume_row(): void
    {
        $session = $this->enrolledTwoLessonCourse();
        $this->actingAs($this->user, 'api');

        $response = null;
        $locks = $this->recordLocks(function () use ($session, &$response): void {
            $response = $this->sample($session, 1, 0);
        });

        $response->assertOk()
            ->assertJsonPath('data.recorded', true)
            ->assertJsonPath('data.tracking_enabled', true);
        self::assertSame('users:update', $locks[0]);
        $sessionLock = array_search('playback_sessions:update', $locks, true);
        $resumeLock = array_search('watching_logs:update', $locks, true);
        self::assertIsInt($sessionLock);
        self::assertIsInt($resumeLock);
        self::assertGreaterThan($sessionLock, $resumeLock);
        self::assertSame('watching_logs:update', $locks[array_key_last($locks)]);
        self::assertNotContains('courses:update', $locks);

        // A replayed sequence is acknowledged from the durable session without
        // a second credit and still takes the learner lock first.
        $replay = null;
        $replayLocks = $this->recordLocks(function () use ($session, &$replay): void {
            $replay = $this->sample($session, 1, 0);
        });
        $replay->assertOk()->assertJsonPath('data.duplicate', true);
        self::assertSame('users:update', $replayLocks[0]);
    }

    #[DataProvider('heartbeatRevocationCases')]
    public function test_heartbeat_uses_enrollment_at_the_learner_lock(bool $preview): void
    {
        $session = $this->enrolledTwoLessonCourse();
        DB::table('lessons')->where('id', $session->lesson_id)->update(['is_opened' => $preview]);
        $this->sample($session, 1, 0)->assertOk()->assertJsonPath('data.recorded', true);
        $resume = (array) DB::table('watching_logs')->sole();
        $evidence = DB::table('lesson_watch_evidence')->get()->toJson();
        $study = DB::table('user_daily_learning_activities')->get()->toJson();
        $this->travel(10)->seconds();

        // The payment reversal owns the same learner lock. Model the state
        // committed by it before the heartbeat takes that lock.
        $revoked = false;
        DB::listen(function (QueryExecuted $query) use (&$revoked): void {
            if (! $revoked && str_contains($query->sql, '"users"') && str_ends_with(rtrim($query->sql), '/* lock:update */')) {
                $revoked = true;
                DB::table('course_enrollments')->where('user_id', $this->user->id)->update(['is_active' => false]);
            }
        });

        $this->recordLocks(function () use ($session, $preview): void {
            $response = $this->sample($session, 2, 10);
            if ($preview) {
                $response->assertOk()
                    ->assertJsonPath('data.preview', true)
                    ->assertJsonPath('data.recorded', false)
                    ->assertJsonPath('data.credited_seconds', 0)
                    ->assertJsonPath('data.reward', null);
            } else {
                $response->assertForbidden();
            }
        });

        self::assertTrue($revoked);
        self::assertSame($preview ? 2 : 1, (int) $session->fresh()->last_sequence);
        self::assertSame($resume, (array) DB::table('watching_logs')->sole());
        self::assertSame($evidence, DB::table('lesson_watch_evidence')->get()->toJson());
        self::assertSame($study, DB::table('user_daily_learning_activities')->get()->toJson());
    }

    public static function heartbeatRevocationCases(): array
    {
        return ['paid reel' => [false], 'public preview' => [true]];
    }

    #[DataProvider('watchHistoryPreferenceChanges')]
    public function test_heartbeat_uses_tracking_preference_at_the_resume_write(bool $enabled): void
    {
        $session = $this->enrolledTwoLessonCourse();
        $this->user->forceFill(['watch_history_enabled' => ! $enabled])->save();
        $this->sample($session, 1, 0)->assertOk()->assertJsonPath('data.tracking_enabled', ! $enabled);
        $this->travel(10)->seconds();

        // A profile save can win the learner lock after evidence is durable
        // and before the resume row is evaluated.
        $learnerLocks = 0;
        DB::connection()->beforeExecuting(function (string $sql) use (&$learnerLocks, $enabled): void {
            if (str_contains($sql, '"users"') && str_ends_with(rtrim($sql), '/* lock:update */') && ++$learnerLocks === 2) {
                DB::table('users')->where('id', $this->user->id)->update(['watch_history_enabled' => $enabled]);
            }
        });

        $this->recordLocks(function () use ($session, $enabled): void {
            $this->sample($session, 2, 10)->assertOk()
                ->assertJsonPath('data.tracking_enabled', $enabled)
                ->assertJsonPath('data.recorded', $enabled)
                ->assertJsonPath('data.learning_evidence.verified_seconds', 10);
        });

        self::assertSame(2, $learnerLocks);
        self::assertSame($enabled ? 10 : 0, (int) DB::table('watching_logs')->sole()->position_seconds);
    }

    public static function watchHistoryPreferenceChanges(): array
    {
        return ['tracking switched off' => [false], 'tracking switched on' => [true]];
    }

    #[DataProvider('accountDeactivationTiming')]
    public function test_in_flight_heartbeat_respects_deactivation_at_each_learner_lock(int $lockNumber): void
    {
        $session = $this->enrolledTwoLessonCourse();
        $this->sample($session, 1, 0)->assertOk();
        $resume = (array) DB::table('watching_logs')->sole();
        $this->travel(10)->seconds();
        $deactivated = false;
        $this->deactivateBeforeLearnerLock($lockNumber, $deactivated);

        $this->recordLocks(function () use ($session): void {
            $this->sample($session, 2, 10)->assertUnauthorized()->assertJsonPath('code', 'unauthenticated');
        });

        self::assertTrue($deactivated);
        self::assertSame($lockNumber, (int) $session->fresh()->last_sequence);
        self::assertSame($lockNumber === 1 ? 0 : 10, (int) DB::table('lesson_watch_evidence')->sole()->verified_seconds);
        self::assertSame($resume, (array) DB::table('watching_logs')->sole());
    }

    public static function accountDeactivationTiming(): array
    {
        return ['before sample admission' => [1], 'before resume write' => [2]];
    }

    public function test_section_completion_uses_the_account_state_locked_for_progress(): void
    {
        $session = $this->enrolledTwoLessonCourse();
        $lesson = Lesson::with('courseSection')->findOrFail($session->lesson_id);
        $evidence = app(LearningEvidenceService::class);
        $evidence->recordHeartbeat($this->user, $lesson, 0, 25);
        $this->travel(10)->seconds();
        self::assertTrue($evidence->recordHeartbeat($this->user, $lesson, 20, 25)['eligible_for_completion']);
        $deactivated = false;
        $this->deactivateBeforeLearnerLock(1, $deactivated);

        $this->recordLocks(function (): void {
            $this->actingAs($this->user, 'api')
                ->postJson("/api/v1/courses/{$this->courseId}/sections/{$this->sectionId}/complete")
                ->assertForbidden();
        });

        self::assertTrue($deactivated);
        self::assertSame(0, DB::table('student_section_progress')->count());
    }

    public function test_rating_locks_learner_then_course_then_rating_and_delete_skips_the_course(): void
    {
        $this->enrolledTwoLessonCourse();
        DB::table('lesson_watch_evidence')->insert([
            'user_id' => $this->user->id, 'lesson_id' => 10, 'course_section_id' => $this->sectionId,
            'duration_seconds' => 25, 'verified_seconds' => 25, 'last_position_seconds' => 25,
            'last_heartbeat_at' => now(), 'completed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $url = '/api/v1/courses/'.$this->courseId.'/rate';
        $this->actingAs($this->user, 'api');

        $rated = null;
        $rateLocks = $this->recordLocks(function () use ($url, &$rated): void {
            $rated = $this->postJson($url, ['rating' => 4, 'version' => 0]);
        });
        $rated->assertOk()->assertJsonPath('data.version', 1)->assertJsonPath('data.ratings_count', 1);
        self::assertSame(['users:update', 'courses:update', 'course_ratings:update'], $rateLocks);

        $removed = null;
        $removeLocks = $this->recordLocks(function () use ($url, &$removed): void {
            $removed = $this->deleteJson($url, ['version' => 1]);
        });
        $removed->assertOk()->assertJsonPath('data.version', 2)->assertJsonPath('data.rating', null);
        self::assertSame(['users:update', 'course_ratings:update'], $removeLocks);
    }

    private function deactivateBeforeLearnerLock(int $lockNumber, bool &$deactivated): void
    {
        $learnerLocks = 0;
        DB::connection()->beforeExecuting(function (string $sql) use (&$learnerLocks, $lockNumber, &$deactivated): void {
            if (str_contains($sql, '"users"') && str_ends_with(rtrim($sql), '/* lock:update */') && ++$learnerLocks === $lockNumber) {
                $deactivated = DB::table('users')->where('id', $this->user->id)->update(['active' => false]) === 1;
            }
        });
    }

    private function enrolledTwoLessonCourse(): PlaybackSession
    {
        DB::table('course_enrollments')->insert([
            'user_id' => $this->user->id,
            'course_id' => $this->courseId,
            'is_active' => true,
            'enrolled_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('lessons')->insert([
            'id' => 11,
            'list_id' => $this->courseId,
            'course_id' => $this->courseId,
            'title' => 'Lesson 11',
            'is_opened' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('course_sections')->insert([
            'course_id' => $this->courseId,
            'module_id' => $this->moduleId,
            'title_ar' => 'قسم 2',
            'title_en' => 'Section 2',
            'section_type' => 'lesson',
            'sectionable_type' => Lesson::class,
            'sectionable_id' => 11,
            'order' => 2,
            'sort_order' => 2,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        foreach ([10, 11] as $lessonId) {
            DB::table('lesson_media_states')->insert([
                'lesson_id' => $lessonId,
                'provider' => 'bunny',
                'status' => 'ready',
                'duration_seconds' => 25,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return $this->playbackSession(10, $this->sectionId);
    }

    private function watchUntilEligible(PlaybackSession $session): void
    {
        $this->actingAs($this->user, 'api');
        $this->sample($session, 1, 0)->assertOk();
        $this->travel(10)->seconds();
        $this->sample($session, 2, 10)->assertOk()
            ->assertJsonPath('data.section_completion', null);
        $this->travel(10)->seconds();
    }

    private function playbackSession(int $lessonId, int $sectionId): PlaybackSession
    {
        return PlaybackSession::query()->create([
            'id' => (string) Str::uuid(),
            'user_id' => $this->user->id,
            'lesson_id' => $lessonId,
            'course_section_id' => $sectionId,
            'started_at' => now(),
            'last_sequence' => 0,
            'last_position_seconds' => 0,
            'source_protocol' => 'hls',
        ]);
    }

    private function sample(PlaybackSession $session, int $sequence, int $position): TestResponse
    {
        return $this->actingAs($this->user, 'api')->postJson('/api/v1/user/watch-history', [
            'lesson_id' => $session->lesson_id,
            'playback_session_id' => $session->id,
            'sequence' => $sequence,
            'position_seconds' => $position,
            'duration_seconds' => 25,
            'event_type' => 'heartbeat',
        ]);
    }
}
