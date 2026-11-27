<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AiInputAttachment;
use App\Services\AiInputAttachmentService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\LearningPlatformTestCase;

final class AiAttachmentStagingTest extends LearningPlatformTestCase
{
    public function test_ai_upload_staging_is_bounded_before_more_bytes_are_written(): void
    {
        Storage::fake('local');
        config()->set('projects.submission_disk', 'local');
        config()->set('openrouter.attachment_staging_max_files_per_user', 1);
        config()->set('openrouter.attachment_staging_max_bytes_per_user', 1024 * 1024);
        $user = $this->user();
        $course = $this->course();
        $service = app(AiInputAttachmentService::class);
        $firstUploadId = (string) Str::uuid();

        $first = $service->store(
            $user,
            $course,
            UploadedFile::fake()->createWithContent('first.txt', 'first attachment'),
            AiInputAttachment::PURPOSE_COURSE_CHAT,
            $firstUploadId
        );

        self::assertSame(AiInputAttachment::READY, $first->status);
        self::assertCount(1, Storage::disk('local')->allFiles('ai_inputs'));
        $replay = $service->store(
            $user,
            $course,
            UploadedFile::fake()->createWithContent('first.txt', 'first attachment'),
            AiInputAttachment::PURPOSE_COURSE_CHAT,
            $firstUploadId
        );
        self::assertSame($first->id, $replay->id);
        self::assertCount(1, Storage::disk('local')->allFiles('ai_inputs'));

        try {
            $service->store(
                $user,
                $course,
                UploadedFile::fake()->createWithContent('second.txt', 'second attachment'),
                AiInputAttachment::PURPOSE_COURSE_CHAT,
                (string) Str::uuid()
            );
            self::fail('A second unclaimed upload must be rejected before storage is written.');
        } catch (\UnexpectedValueException $exception) {
            self::assertSame('AI attachment staging limit reached.', $exception->getMessage());
        }

        self::assertSame(1, AiInputAttachment::query()->count());
        self::assertCount(1, Storage::disk('local')->allFiles('ai_inputs'));
    }

    public function test_an_inflight_ai_upload_replay_never_becomes_a_second_writer(): void
    {
        Storage::fake('local');
        config()->set('projects.submission_disk', 'local');
        $user = $this->user();
        $course = $this->course();
        $uploadId = (string) Str::uuid();
        $content = 'same inflight attachment';
        AiInputAttachment::query()->create([
            'public_id' => (string) Str::uuid(),
            'user_id' => $user->id,
            'course_id' => $course->id,
            'client_upload_id' => $uploadId,
            'purpose' => AiInputAttachment::PURPOSE_COURSE_CHAT,
            'storage_disk' => 'local',
            'storage_path' => 'ai_inputs/reserved.txt',
            'original_file_name' => 'reserved.txt',
            'mime_type' => 'text/plain',
            'size_bytes' => strlen($content),
            'sha256' => hash('sha256', $content),
            'status' => AiInputAttachment::ALLOCATING,
        ]);

        try {
            app(AiInputAttachmentService::class)->store(
                $user,
                $course,
                UploadedFile::fake()->createWithContent('reserved.txt', $content),
                AiInputAttachment::PURPOSE_COURSE_CHAT,
                $uploadId
            );
            self::fail('An inflight idempotency key must not create another storage writer.');
        } catch (\UnexpectedValueException $exception) {
            self::assertSame('AI upload id was reused for different content.', $exception->getMessage());
        }

        self::assertSame(0, count(Storage::disk('local')->allFiles('ai_inputs')));
        self::assertSame(AiInputAttachment::ALLOCATING, AiInputAttachment::query()->sole()->status);
    }

    public function test_abandoned_ai_upload_reservation_is_pruned_with_its_bytes(): void
    {
        Storage::fake('local');
        $user = $this->user();
        $course = $this->course();
        $path = "ai_inputs/{$user->id}/{$course->id}/abandoned.txt";
        Storage::disk('local')->put($path, 'abandoned');
        AiInputAttachment::query()->create([
            'public_id' => (string) Str::uuid(),
            'user_id' => $user->id,
            'course_id' => $course->id,
            'client_upload_id' => (string) Str::uuid(),
            'purpose' => AiInputAttachment::PURPOSE_COURSE_CHAT,
            'storage_disk' => 'local',
            'storage_path' => $path,
            'original_file_name' => 'abandoned.txt',
            'mime_type' => 'text/plain',
            'size_bytes' => 9,
            'sha256' => hash('sha256', 'abandoned'),
            'status' => AiInputAttachment::ALLOCATING,
            'created_at' => now()->subHour(),
            'updated_at' => now()->subHour(),
        ]);

        $this->artisan('data:prune-operational', ['--limit' => 100])->assertSuccessful();

        self::assertFalse(Storage::disk('local')->exists($path));
        self::assertSame(0, AiInputAttachment::query()->count());
    }
}
