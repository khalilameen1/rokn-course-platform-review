<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\PortfolioVideoUpload;
use App\Models\PortfolioItem;
use App\Http\Middleware\RequireAdminMfa;
use App\Models\BunnyDirectUpload;
use App\Models\BunnyVideoCleanupCandidate;
use App\Models\Course;
use App\Models\User;
use App\Services\BunnyDirectUploadService;
use App\Services\BunnyMediaRegistry;
use App\Services\BunnyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Mockery;
use Tests\TestCase;

final class BunnyDirectUploadLeaseTest extends TestCase
{
    use RefreshDatabase;

    public function test_recovery_keeps_course_and_portfolio_uploads_renewed_during_provider_lookup(): void
    {
        [$user, $course] = $this->authoringContext();
        $key = '96e07193-d6a9-4b62-9976-b652b4e4f8a7';
        $direct = $this->allocation($user, $course, $key, now()->subMinutes(10));
        $item = PortfolioItem::query()->create(['user_id' => $user->id, 'title' => 'مشروع']);
        $portfolio = PortfolioVideoUpload::query()->create([
            'user_id' => $user->id, 'portfolio_item_id' => $item->id,
            'idempotency_key' => $key, 'allocation_token' => $key,
            'request_hash' => str_repeat('a', 64), 'content_sha256' => str_repeat('b', 64),
            'size_bytes' => 1024, 'mime_type' => 'video/mp4', 'original_name' => 'project.mp4',
            'status' => 'allocating', 'expires_at' => now()->addDay(),
        ]);
        PortfolioVideoUpload::query()->whereKey($portfolio->id)->update(['updated_at' => now()->subMinutes(10)]);
        $guid = '12345678-1234-4234-8234-123456789abe';
        $bunny = $this->mock(BunnyService::class);
        foreach (['rokn' => $direct, 'rokn-portfolio' => $portfolio] as $prefix => $upload) {
            $bunny->shouldReceive('findVideoGuidsByTitleMarker')->once()->with("[$prefix:$key]")
                ->andReturnUsing(function () use ($upload, $guid): array {
                    $upload->update(['status' => 'pending', 'video_guid' => $guid]);

                    return [$guid];
                });
        }

        $this->artisan('bunny:recover-allocations')->assertSuccessful();
        self::assertSame('pending', $direct->fresh()->status);
        self::assertSame('pending', $portfolio->fresh()->status);
        self::assertFalse(BunnyVideoCleanupCandidate::query()->where('video_guid', $guid)->exists());
    }

    public function test_empty_lookup_yields_to_the_next_upload_and_is_revisited(): void
    {
        [$owner, $course] = $this->authoringContext();
        $old = now()->subMinutes(10);
        $first = $this->allocation($owner, $course, '3cb7e8b3-9563-4219-857e-d08134cc02e1', $old);
        $second = $this->allocation($owner, $course, '5917e8b6-ca83-4043-b855-193fe3588dc4', $old);
        $bunny = $this->mock(BunnyService::class);
        $firstMarker = '[rokn:'.$first->idempotency_key.']';
        $secondMarker = '[rokn:'.$second->idempotency_key.']';
        $bunny->shouldReceive('findVideoGuidsByTitleMarker')->with($firstMarker)->once()->ordered()->andReturn([]);
        $bunny->shouldReceive('findVideoGuidsByTitleMarker')->with($secondMarker)->once()->ordered()
            ->andReturn(['9ae023d8-ab1e-48eb-b816-cd24eb932a94']);
        $bunny->shouldReceive('findVideoGuidsByTitleMarker')->with($firstMarker)->once()->ordered()->andReturn([]);
        for ($sweep = 0; $sweep < 3; $sweep++) {
            $this->artisan('bunny:recover-allocations', ['--limit' => 1])->assertSuccessful();
        }
        self::assertSame('failed', $second->fresh()->status);
        self::assertSame('allocating', $first->fresh()->status);
        self::assertEquals($first->updated_at, $first->fresh()->updated_at);
    }

    public function test_a_fresh_allocation_cannot_be_taken_over(): void
    {
        [$admin, $course] = $this->authoringContext();
        $key = '96e07193-d6a9-4b62-9976-b652b4e4f8a7';
        $this->allocation($admin, $course, $key, now());

        $bunny = Mockery::mock(BunnyService::class);
        $mediaRegistry = Mockery::mock(BunnyMediaRegistry::class);
        $this->app->instance(BunnyMediaRegistry::class, $mediaRegistry);
        $bunny->shouldNotReceive('createVideo');

        $this->expectException(ValidationException::class);
        (new BunnyDirectUploadService($bunny, $mediaRegistry))->issue(
            $course,
            $admin,
            'الدرس الأول',
            1024,
            'video/mp4',
            'lesson.mp4',
            $key,
            null,
            (int) $course->authoring_version
        );
    }

    public function test_http_allocation_retry_returns_a_resumable_conflict_without_creating_another_video(): void
    {
        [$admin, $course] = $this->authoringContext();
        $key = '96e07193-d6a9-4b62-9976-b652b4e4f8a7';
        $session = $this->allocation($admin, $course, $key, now());
        $originalUpdatedAt = $session->updated_at?->toISOString();

        $bunny = Mockery::mock(BunnyService::class);
        $mediaRegistry = Mockery::mock(BunnyMediaRegistry::class);
        $this->app->instance(BunnyMediaRegistry::class, $mediaRegistry);
        $bunny->shouldNotReceive('createVideo');
        $this->app->instance(BunnyService::class, $bunny);
        $this->withoutMiddleware(RequireAdminMfa::class);

        $this->actingAs($admin)
            ->postJson(route('admin.courses.sections.video-uploads.store', $course), [
                'title' => 'الدرس الأول',
                'size' => 1024,
                'mime' => 'video/mp4',
                'original_name' => 'lesson.mp4',
                'idempotency_key' => $key,
                'authoring_version' => (int) $course->authoring_version,
            ])
            ->assertStatus(409)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'bunny_upload_allocation_in_progress')
            ->assertJsonPath('errors.idempotency_key.0', "ما زال تجهيز الرفع جاريًا\nحاول بعد لحظات");

        self::assertSame(1, BunnyDirectUpload::query()->count());
        $preserved = BunnyDirectUpload::query()->sole();
        self::assertSame($session->id, $preserved->id);
        self::assertSame('allocating', $preserved->status);
        self::assertSame($session->allocation_token, $preserved->allocation_token);
        self::assertSame($originalUpdatedAt, $preserved->updated_at?->toISOString());
    }

    public function test_a_stale_allocation_is_reclaimed_and_the_remote_guid_is_persisted_before_cleanup(): void
    {
        [$admin, $course] = $this->authoringContext();
        $key = '96e07193-d6a9-4b62-9976-b652b4e4f8a7';
        $session = $this->allocation($admin, $course, $key, now()->subMinutes(5));
        $guid = '12345678-1234-4234-8234-123456789abc';

        Crypt::shouldReceive('encryptString')->once()->andReturn('signed-claim');
        $bunny = Mockery::mock(BunnyService::class);
        $mediaRegistry = Mockery::mock(BunnyMediaRegistry::class);
        $this->app->instance(BunnyMediaRegistry::class, $mediaRegistry);
        $bunny->shouldReceive('findVideoGuidsByTitleMarker')
            ->once()
            ->with('[rokn:'.$key.']')
            ->andReturn([]);
        $bunny->shouldReceive('createVideo')->once()->andReturn([
            'guid' => $guid,
            'title' => 'الدرس الأول',
        ]);
        $mediaRegistry->shouldReceive('queueVideoCleanup')->once()->andReturnUsing(
            function (string $videoId) use ($guid): BunnyVideoCleanupCandidate {
                self::assertSame($guid, $videoId);
                self::assertSame(
                    $guid,
                    BunnyDirectUpload::query()->firstOrFail()->video_guid,
                    'The recoverable remote identifier must be durable before the next fallible operation.'
                );

                return BunnyVideoCleanupCandidate::query()->create([
                    'video_guid' => $guid,
                    'reason' => 'direct_upload_pending',
                    'eligible_after' => now()->addDay(),
                    'requires_review' => false,
                ]);
            }
        );
        $bunny->shouldReceive('directUploadAuthorization')->once()->with($guid)->andReturn([
            'authorizationSignature' => 'signature',
            'authorizationExpire' => now()->addMinutes(30)->timestamp,
            'videoLibraryId' => 123,
        ]);

        $result = (new BunnyDirectUploadService($bunny, $mediaRegistry))->issue(
            $course,
            $admin,
            'الدرس الأول',
            1024,
            'video/mp4',
            'lesson.mp4',
            $key,
            null,
            (int) $course->authoring_version
        );

        self::assertSame($guid, $result['video_id']);
        self::assertSame('signed-claim', $result['claim']);
        self::assertSame($session->id, BunnyDirectUpload::query()->sole()->id);
        self::assertSame('pending', BunnyDirectUpload::query()->sole()->status);
        self::assertNull(BunnyDirectUpload::query()->sole()->allocation_token);
    }

    public function test_a_remote_guid_left_on_a_stale_allocation_is_queued_for_cleanup(): void
    {
        [$admin, $course] = $this->authoringContext();
        $key = '96e07193-d6a9-4b62-9976-b652b4e4f8a7';
        $oldGuid = '12345678-1234-4234-8234-123456789abe';
        $session = $this->allocation($admin, $course, $key, now()->subMinutes(5));
        DB::table('bunny_direct_uploads')->where('id', $session->id)->update([
            'video_guid' => $oldGuid,
            'updated_at' => now()->subMinutes(5),
        ]);

        $bunny = Mockery::mock(BunnyService::class);
        $mediaRegistry = Mockery::mock(BunnyMediaRegistry::class);
        $this->app->instance(BunnyMediaRegistry::class, $mediaRegistry);
        $mediaRegistry->shouldReceive('queueVideoCleanup')
            ->once()
            ->with($oldGuid, null, 'direct_upload_stale_allocation', 1)
            ->andReturnUsing(fn (): BunnyVideoCleanupCandidate => BunnyVideoCleanupCandidate::query()->create([
                'video_guid' => $oldGuid,
                'reason' => 'direct_upload_stale_allocation',
                'eligible_after' => now()->addHour(),
                'requires_review' => true,
            ]));
        $bunny->shouldReceive('createVideo')->once()->andReturnNull();

        try {
            (new BunnyDirectUploadService($bunny, $mediaRegistry))->issue(
                $course,
                $admin,
                'الدرس الأول',
                1024,
                'video/mp4',
                'lesson.mp4',
                $key,
                null,
                (int) $course->authoring_version
            );
            self::fail('The replacement allocation should report the simulated provider failure.');
        } catch (\RuntimeException $exception) {
            self::assertSame('تعذر تجهيز مساحة رفع الفيديو', $exception->getMessage());
        }

        $candidate = BunnyVideoCleanupCandidate::query()->where('video_guid', $oldGuid)->firstOrFail();
        self::assertFalse($candidate->requires_review);
        self::assertNotNull($candidate->reviewed_at);
        self::assertSame($admin->id, $candidate->reviewed_by);
        self::assertSame('failed', BunnyDirectUpload::query()->findOrFail($session->id)->status);
    }

    public function test_authorization_renewal_slides_the_upload_and_cleanup_leases_together(): void
    {
        [$admin, $course] = $this->authoringContext();
        $guid = '12345678-1234-4234-8234-123456789abc';
        $oldExpiry = now()->addHour();
        $session = BunnyDirectUpload::query()->create([
            'user_id' => $admin->id,
            'course_id' => $course->id,
            'idempotency_key' => '96e07193-d6a9-4b62-9976-b652b4e4f8a7',
            'request_hash' => str_repeat('a', 64),
            'video_guid' => $guid,
            'status' => 'pending',
            'expires_at' => $oldExpiry,
        ]);
        BunnyVideoCleanupCandidate::query()->create([
            'video_guid' => $guid,
            'reason' => 'direct_upload_pending',
            'eligible_after' => $oldExpiry,
            'requires_review' => false,
            'reviewed_at' => now(),
        ]);
        $claim = Crypt::encryptString(json_encode([
            'v' => 2,
            'upload_id' => $session->id,
            'video_id' => $guid,
            'course_id' => $course->id,
            'section_id' => null,
            'admin_id' => $admin->id,
            'size' => 1024,
            'mime' => 'video/mp4',
            'title' => 'الدرس الأول',
            'authoring_version' => (int) $course->authoring_version,
            'expires_at' => $oldExpiry->timestamp,
        ], JSON_THROW_ON_ERROR));

        $bunny = Mockery::mock(BunnyService::class);
        $mediaRegistry = Mockery::mock(BunnyMediaRegistry::class);
        $this->app->instance(BunnyMediaRegistry::class, $mediaRegistry);
        $bunny->shouldReceive('directUploadAuthorization')->once()->with($guid)->andReturn([
            'headers' => ['VideoId' => $guid],
            'authorization_expires_at' => now()->addMinutes(30)->toIso8601String(),
            'authorization_expires_in_seconds' => 1800,
        ]);

        $result = (new BunnyDirectUploadService($bunny, $mediaRegistry))->authorization($course, $admin, $claim);
        $renewed = BunnyDirectUpload::query()->findOrFail($session->id);
        $candidate = BunnyVideoCleanupCandidate::query()->where('video_guid', $guid)->firstOrFail();
        $renewedClaim = json_decode(Crypt::decryptString($result['claim']), true, 16, JSON_THROW_ON_ERROR);

        self::assertTrue($renewed->expires_at->greaterThan($oldExpiry));
        self::assertSame($renewed->expires_at->timestamp, $candidate->eligible_after->timestamp);
        self::assertSame($renewed->expires_at->timestamp, $renewedClaim['expires_at']);
        self::assertSame($result['claim_expires_at'], $renewed->expires_at->toIso8601String());
    }

    /** @return array{User, Course} */
    private function authoringContext(): array
    {
        $admin = new User([
            'name' => 'Moderator',
            'email' => 'moderator@example.test',
            'password' => 'unused',
        ]);
        $admin->forceFill(['role' => 'moderator', 'active' => true])->save();

        $course = new Course([
            'name_ar' => 'كورس اختباري',
        ]);
        $course->forceFill([
            'tenant_id' => 1,
            'course_type' => 'online',
            'is_coming_soon' => true,
            'is_catalog_visible' => false,
            'authoring_version' => 1,
        ])->save();

        return [$admin, $course];
    }

    private function allocation(User $admin, Course $course, string $key, \DateTimeInterface $updatedAt): BunnyDirectUpload
    {
        $hash = hash('sha256', json_encode([
            'course' => (int) $course->id,
            'section' => null,
            'title' => 'الدرس الأول',
            'size' => 1024,
            'mime' => 'video/mp4',
            'original_name' => 'lesson.mp4',
            'authoring_version' => (int) $course->authoring_version,
        ], JSON_THROW_ON_ERROR));
        $session = BunnyDirectUpload::query()->create([
            'user_id' => $admin->id,
            'course_id' => $course->id,
            'idempotency_key' => $key,
            'request_hash' => $hash,
            'allocation_token' => '12345678-1234-4234-8234-123456789abd',
            'status' => 'allocating',
            'expires_at' => now()->addDay(),
        ]);
        DB::table('bunny_direct_uploads')->where('id', $session->id)->update([
            'created_at' => $updatedAt,
            'updated_at' => $updatedAt,
        ]);

        return $session->fresh();
    }
}
