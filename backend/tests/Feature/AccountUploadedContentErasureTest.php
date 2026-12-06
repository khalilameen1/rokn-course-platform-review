<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\DeleteAccountFile;
use App\Models\AccountFileDeletion;
use App\Models\BunnyVideoAllocationIntent;
use App\Models\BunnyVideoCleanupCandidate;
use App\Models\Course;
use App\Models\PortfolioItem;
use App\Models\PortfolioVideoUpload;
use App\Models\Project;
use App\Models\ProjectSubmission;
use App\Models\User;
use App\Services\AccountDeletionService;
use App\Services\AccountUploadedContentErasureService;
use App\Services\BunnyService;
use App\Services\StoredFileReferenceService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

final class AccountUploadedContentErasureTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        self::assertSame('testing', app()->environment());
        self::assertSame(':memory:', DB::connection()->getDatabaseName());
        // Real outer commits exercise cleanup dispatch, not a test transaction.
        $this->artisan('migrate:fresh')->assertExitCode(0);
        Queue::fake();
        Http::preventStrayRequests();
        foreach (['local', 'public', 'feedback', 'certificates'] as $disk) {
            Storage::fake($disk);
        }
        config(['certificate.disk' => 'certificates']);
        $this->freezeSecond();
    }

    public function test_deletion_releases_all_owned_uploads_without_erasing_another_learners_content(): void
    {
        $owned = $this->fixture('owned');
        $other = $this->fixture('other');
        $otherBefore = $this->snapshot($other);

        $result = app(AccountDeletionService::class)->delete($owned['user']);

        self::assertTrue($result['local_cleanup_pending']);
        self::assertSame($otherBefore, $this->snapshot($other));
        self::assertNull(User::withTrashed()->findOrFail($owned['user']->id)->profile_image);
        foreach (['ai_input_attachments', 'feedback_reports', 'feedback_attachments', 'photos'] as $table) {
            self::assertNull(DB::table($table)->find($owned['rows'][$table]));
        }
        $submission = ProjectSubmission::query()->findOrFail($owned['rows']['project_submissions']);
        foreach (['submission_text', 'submission_file', 'original_file_name', 'mime_type', 'file_size', 'submission_metadata', 'feedback'] as $field) {
            self::assertNull($submission->$field);
        }
        self::assertSame('passed', $submission->review_status);
        self::assertSame(90, $submission->score);
        self::assertSame(['rubric_version' => 1], $submission->evaluation_snapshot);
        $certificate = DB::table('certificates')->find($owned['rows']['certificates']);
        self::assertSame('pending', $certificate->image_path);
        self::assertSame('revoked', $certificate->status);
        self::assertNotNull($certificate->revoked_at);
        self::assertNull($certificate->holder_name);

        $ledger = AccountFileDeletion::query()->get();
        self::assertEqualsCanonicalizing($owned['files'], $ledger->map(
            static fn (AccountFileDeletion $row): array => ['disk' => $row->disk, 'path' => $row->path]
        )->all());
        Queue::assertPushed(DeleteAccountFile::class, count($owned['files']));
        foreach ($ledger as $row) {
            self::assertSame($owned['user']->id, $row->user_id);
            // Neither the content owner nor identity deletion may remove bytes.
            Storage::disk($row->disk)->assertExists($row->path);
            (new DeleteAccountFile($row->id))->handle(app(StoredFileReferenceService::class));
            Storage::disk($row->disk)->assertMissing($row->path);
            self::assertSame(AccountFileDeletion::STATUS_COMPLETED, $row->fresh()->status);
        }
        foreach ($other['files'] as $file) {
            Storage::disk($file['disk'])->assertExists($file['path']);
        }
        Http::assertNothingSent();
    }

    public function test_backfill_erases_legacy_feedback_only_for_already_anonymized_deleted_accounts(): void
    {
        $erased = $this->fixture('erased');
        $active = $this->fixture('active');
        $softDeleted = $this->fixture('soft-deleted');
        $erased['user']->forceFill([
            'email' => 'deleted-123-archived@deleted.rokn.local',
            'deleted_at' => now(),
        ])->save();
        $softDeleted['user']->forceFill(['deleted_at' => now()])->save();
        $activeBefore = $this->snapshot($active);
        $softDeletedBefore = $this->snapshot($softDeleted);

        $migration = require database_path('migrations/2026_11_24_000006_erase_project_feedback_for_deleted_accounts.php');
        $migration->up();

        $submission = ProjectSubmission::query()->findOrFail($erased['rows']['project_submissions']);
        self::assertNull($submission->feedback);
        self::assertSame(90, $submission->score);
        self::assertSame('passed', $submission->review_status);
        self::assertSame($activeBefore, $this->snapshot($active));
        self::assertSame($softDeletedBefore, $this->snapshot($softDeleted));
    }

    public function test_unattached_video_references_survive_account_deletion_until_bunny_confirms_cleanup(): void
    {
        $user = User::query()->forceCreate([
            'name' => 'Portfolio learner', 'email' => 'video-erasure@example.test',
            'password' => 'unused', 'role' => 'client', 'active' => true,
        ]);
        $item = PortfolioItem::query()->create(['user_id' => $user->id, 'title' => 'Video draft']);
        $guids = [];
        foreach (['pending', 'allocating', 'allocating_without_guid'] as $phase) {
            $guid = $phase === 'allocating_without_guid' ? null : (string) Str::uuid();
            if ($guid !== null) {
                $guids[] = $guid;
            }
            PortfolioVideoUpload::query()->create([
                'user_id' => $user->id,
                'portfolio_item_id' => $item->id,
                'idempotency_key' => (string) Str::uuid(),
                'request_hash' => str_repeat('a', 64),
                'content_sha256' => str_repeat('b', 64),
                'size_bytes' => 1024,
                'mime_type' => 'video/mp4',
                'original_name' => 'private.mp4',
                'video_guid' => $guid,
                'status' => $phase === 'pending' ? 'pending' : 'allocating',
                'expires_at' => now()->addDay(),
            ]);
        }
        $previousCandidate = BunnyVideoCleanupCandidate::query()->create([
            'video_guid' => $guids[0],
            'reason' => 'portfolio_direct_upload_pending',
            'requires_review' => false,
            'reviewed_at' => now(),
            'eligible_after' => now()->addDay(),
        ]);

        $result = app(AccountDeletionService::class)->delete($user);

        self::assertTrue($result['remote_portfolio_cleanup_pending']);
        $this->assertDatabaseMissing('portfolio_items', ['id' => $item->id]);
        $this->assertDatabaseMissing('portfolio_video_uploads', ['portfolio_item_id' => $item->id]);
        self::assertTrue($previousCandidate->fresh()->eligible_after->equalTo(now()));
        self::assertSame(2, BunnyVideoCleanupCandidate::query()->whereIn('video_guid', $guids)
            ->whereNull('remote_deleted_at')->count());
        $legacyIntent = BunnyVideoAllocationIntent::query()->sole();
        self::assertSame(BunnyVideoAllocationIntent::LEGACY_PORTFOLIO_CLEANUP, $legacyIntent->context);
        Http::assertNothingSent();

        $bunny = $this->mock(BunnyService::class);
        $legacyGuid = (string) Str::uuid();
        $this->travel(6)->minutes();
        $bunny->shouldReceive('findVideoGuidsByTitleMarker')->once()
            ->with($legacyIntent->providerMarker())->andReturn([$legacyGuid]);
        $this->artisan('bunny:recover-allocations')->assertSuccessful();
        $this->assertDatabaseHas('bunny_video_cleanup_candidates', [
            'video_guid' => $legacyGuid,
            'requires_review' => true,
        ]);
        foreach ($guids as $guid) {
            $bunny->shouldReceive('deleteVideo')->once()->with($guid)->andReturn(true);
        }
        $this->artisan('bunny:cleanup-videos')->assertSuccessful();
        self::assertSame(2, BunnyVideoCleanupCandidate::query()->whereIn('video_guid', $guids)
            ->whereNotNull('remote_deleted_at')->count());
    }

    public function test_identity_failure_restores_content_and_discards_cleanup_before_a_successful_retry(): void
    {
        $owned = $this->fixture('rollback');
        $before = $this->snapshot($owned);
        $failOnce = true;
        User::saving(static function (User $user) use (&$failOnce): void {
            if ($failOnce && $user->name === 'حساب محذوف') {
                $failOnce = false;
                throw new \RuntimeException('identity write failed');
            }
        });
        try {
            app(AccountDeletionService::class)->delete($owned['user']);
            self::fail('Identity and content erasure must roll back together.');
        } catch (\RuntimeException $error) {
            self::assertSame('identity write failed', $error->getMessage());
        }
        self::assertSame($before, $this->snapshot($owned));
        self::assertSame(0, AccountFileDeletion::query()->count());
        Queue::assertNothingPushed();
        foreach ($owned['files'] as $file) {
            Storage::disk($file['disk'])->assertExists($file['path']);
        }
        app(AccountDeletionService::class)->delete($owned['user']);
        self::assertNotNull(User::withTrashed()->findOrFail($owned['user']->id)->deleted_at);
        self::assertSame(count($owned['files']), AccountFileDeletion::query()->count());
        Queue::assertPushed(DeleteAccountFile::class, count($owned['files']));
    }

    public function test_owned_avatar_url_is_retired_only_after_the_last_stored_alias_is_released(): void
    {
        $cdn = 'https://media.example.test/public';
        Storage::fake('public', ['url' => $cdn]);
        $owner = $this->fixture('avatar-owner');
        $other = $this->fixture('avatar-reference');
        $path = 'avatar-owner/profile.jpg';
        $owner['user']->forceFill(['profile_image' => $cdn.'/'.$path])->save();
        $other['user']->forceFill(['profile_image' => '/storage/'.$path])->save();

        app(AccountDeletionService::class)->delete($owner['user']);
        $release = AccountFileDeletion::query()->where('disk', 'public')->where('path_hash', hash('sha256', $path))->sole();
        self::assertSame($path, $release->path);
        $references = app(StoredFileReferenceService::class);
        self::assertTrue($references->isReferenced('public', $path));
        (new DeleteAccountFile($release->id))->handle($references);
        Storage::disk('public')->assertExists($path);

        $other['user']->forceFill(['profile_image' => $cdn.'/'.$path.'?v=2'])->save();
        self::assertTrue($references->isReferenced('public', $path));
        app(AccountDeletionService::class)->delete($other['user']);
        self::assertFalse($references->isReferenced('public', $path));
        (new DeleteAccountFile($release->id))->handle($references);
        Storage::disk('public')->assertMissing($path);
    }

    public function test_external_profile_images_and_pending_certificates_are_not_disk_cleanup_targets(): void
    {
        $owned = $this->fixture('external');
        $owned['user']->forceFill(['profile_image' => 'https://example.test/avatar.jpg'])->save();
        DB::table('certificates')->where('id', $owned['rows']['certificates'])->update(['image_path' => 'pending']);
        app(AccountDeletionService::class)->delete($owned['user']);
        $paths = AccountFileDeletion::query()->get()->pluck('path')->all();
        self::assertCount(count($owned['files']) - 3, $paths);
        self::assertNotContains('https://example.test/avatar.jpg', $paths);
        self::assertNotContains('pending', $paths);
        self::assertSame('revoked', DB::table('certificates')->where('id', $owned['rows']['certificates'])->value('status'));
    }

    public function test_each_content_entry_requires_the_callers_transaction(): void
    {
        $owner = app(AccountUploadedContentErasureService::class);
        foreach ([
            static fn () => $owner->eraseLearningFilesWithinDeletion(new User(['id' => 7])),
            static fn () => $owner->eraseSupportFilesWithinDeletion(7),
            static fn () => $owner->eraseLegacyPhotosWithinDeletion(7),
        ] as $erase) {
            try {
                $erase();
                self::fail('Content erasure must not start an independent transaction.');
            } catch (\LogicException $error) {
                self::assertStringContainsString('account-deletion transaction', $error->getMessage());
            }
        }
        self::assertSame(0, DB::transactionLevel());
        Queue::assertNothingPushed();
    }

    public function test_content_owner_returns_paths_without_taking_over_identity_ledger_or_dispatch(): void
    {
        $owned = $this->fixture('boundary');
        $owner = app(AccountUploadedContentErasureService::class);
        $identityBefore = $owned['user']->fresh()->getAttributes();
        $files = DB::transaction(function () use ($owner, $owned): array {
            $locked = User::query()->lockForUpdate()->findOrFail($owned['user']->id);

            return array_merge(
                $owner->eraseLearningFilesWithinDeletion($locked),
                $owner->eraseSupportFilesWithinDeletion($locked->id),
                $owner->eraseLegacyPhotosWithinDeletion($locked->id)
            );
        });
        self::assertEqualsCanonicalizing($owned['files'], array_values(array_unique($files, SORT_REGULAR)));
        self::assertSame($identityBefore, $owned['user']->fresh()->getAttributes());
        self::assertSame(0, AccountFileDeletion::query()->count());
        Queue::assertNothingPushed();
        foreach ($owned['files'] as $file) {
            Storage::disk($file['disk'])->assertExists($file['path']);
        }
    }

    public function test_legacy_photos_belonging_to_a_different_model_are_not_erased(): void
    {
        $owned = $this->fixture('morph');
        $photoId = DB::table('photos')->insertGetId([
            'photoable_type' => Course::class, 'photoable_id' => $owned['user']->id, 'path' => 'courses/cover.jpg',
        ]);
        Storage::disk('public')->put('courses/cover.jpg', 'Course artwork');
        app(AccountDeletionService::class)->delete($owned['user']);
        self::assertSame('courses/cover.jpg', DB::table('photos')->where('id', $photoId)->value('path'));
        self::assertNotContains('courses/cover.jpg', AccountFileDeletion::query()->get()->pluck('path')->all());
        Storage::disk('public')->assertExists('courses/cover.jpg');
    }

    private function snapshot(array $fixture): array
    {
        $snapshot = ['users' => (array) DB::table('users')->find($fixture['user']->id)];
        foreach ($fixture['rows'] as $table => $id) {
            $snapshot[$table] = (array) DB::table($table)->find($id);
        }

        return $snapshot;
    }

    /** @return array{user: User, rows: array<string, int>, files: list<array{disk: string, path: string}>} */
    private function fixture(string $key): array
    {
        $user = User::query()->forceCreate(['name' => $key, 'email' => $key.'@example.test',
            'password' => 'unused', 'role' => 'client', 'active' => true, 'profile_image' => $key.'/profile.jpg']);
        $course = Course::query()->forceCreate(['tenant_id' => 1, 'name_ar' => 'Erasure fixture',
            'price' => 900, 'authoring_version' => 1, 'is_coming_soon' => true, 'is_catalog_visible' => false]);
        $submission = ProjectSubmission::query()->create([
            'public_id' => (string) Str::uuid(), 'user_id' => $user->id, 'project_id' => Project::factory()->create()->id,
            'idempotency_key' => (string) Str::uuid(), 'submitted_at' => now(),
            'submission_text' => 'Private learner text', 'submission_file' => $key.'/project.pdf',
            'original_file_name' => 'private.pdf', 'mime_type' => 'application/pdf', 'file_size' => 10,
            'feedback' => 'Private project report for '.$user->email,
            'submission_metadata' => ['storage_disk' => 'local', 'files' => [
                ['path' => $key.'/project.pdf', 'storage_disk' => 'local'],
                ['path' => $key.'/extra.jpg', 'storage_disk' => 'public'],
                ['path' => ''], null,
            ]], 'review_status' => 'passed', 'score' => 90, 'evaluation_snapshot' => ['rubric_version' => 1],
        ]);
        $rows = ['project_submissions' => $submission->id];
        $rows['ai_input_attachments'] = DB::table('ai_input_attachments')->insertGetId([
            'public_id' => (string) Str::uuid(), 'client_upload_id' => (string) Str::uuid(),
            'user_id' => $user->id, 'course_id' => $course->id, 'purpose' => 'project_submission',
            'storage_disk' => 'local', 'storage_path' => $key.'/project.pdf',
            'original_file_name' => 'private.pdf', 'mime_type' => 'application/pdf',
            'size_bytes' => 10, 'sha256' => str_repeat('a', 64),
        ]);
        $rows['certificates'] = DB::table('certificates')->insertGetId([
            'user_id' => $user->id, 'course_id' => $course->id, 'image_path' => $key.'/certificate.png',
            'generated_at' => now(), 'holder_name' => $key,
        ]);
        $rows['feedback_reports'] = DB::table('feedback_reports')->insertGetId([
            'public_id' => (string) Str::ulid(), 'user_id' => $user->id, 'category' => 'bug', 'message' => 'Private report',
        ]);
        $rows['feedback_attachments'] = DB::table('feedback_attachments')->insertGetId([
            'feedback_report_id' => $rows['feedback_reports'], 'disk' => 'feedback',
            'path' => $key.'/support.png', 'mime_type' => 'image/png', 'size_bytes' => 10,
        ]);
        $rows['photos'] = DB::table('photos')->insertGetId([
            'photoable_type' => User::class, 'photoable_id' => $user->id, 'path' => $key.'/legacy.jpg',
        ]);
        $files = [
            ['disk' => 'public', 'path' => $key.'/profile.jpg'],
            ['disk' => 'local', 'path' => $key.'/project.pdf'],
            ['disk' => 'public', 'path' => $key.'/project.pdf'],
            ['disk' => 'public', 'path' => $key.'/extra.jpg'],
            ['disk' => 'certificates', 'path' => $key.'/certificate.png'],
            ['disk' => 'public', 'path' => $key.'/certificate.png'],
            ['disk' => 'feedback', 'path' => $key.'/support.png'],
            ['disk' => 'public', 'path' => $key.'/legacy.jpg'],
        ];
        foreach ($files as $file) {
            Storage::disk($file['disk'])->put($file['path'], 'Private bytes');
        }

        return compact('user', 'rows', 'files');
    }
}
