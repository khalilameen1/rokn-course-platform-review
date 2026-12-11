<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\AttachmentUploadRejected;
use App\Models\AiInputAttachment;
use App\Models\Order;
use App\Services\AiInputAttachmentService;
use App\Services\ProjectSubmissionInputService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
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
            self::assertInstanceOf(AttachmentUploadRejected::class, $exception);
            self::assertSame('limit_reached', $exception->reason);
        }

        self::assertSame(1, AiInputAttachment::query()->count());
        self::assertCount(1, Storage::disk('local')->allFiles('ai_inputs'));
    }

    public function test_disabling_word_uploads_preserves_an_accepted_attachment_receipt(): void
    {
        Storage::fake('local');
        config(['projects.submission_disk' => 'local']);
        $user = $this->user();
        $course = $this->course();
        $attachments = app(AiInputAttachmentService::class);
        $input = app(ProjectSubmissionInputService::class);
        $purpose = AiInputAttachment::PURPOSE_COURSE_CHAT;
        $uploadId = (string) Str::uuid();
        $path = tempnam(sys_get_temp_dir(), 'rokn-attachment-policy-');
        self::assertIsString($path);
        try {
            $word = new PhpWord;
            $word->addSection()->addText('ملاحظات عن تنفيذ المشروع');
            IOFactory::createWriter($word, 'Word2007')->save($path);
            $file = new UploadedFile($path, 'notes.docx', null, null, true);
            $first = $attachments->store($user, $course, $file, $purpose, $uploadId);
            self::assertSame(AiInputAttachment::READY, $first->status);
            $fingerprint = $input->fingerprint(null, [$file]);

            config(['learner_contracts.coach_attachment_types' => ['text/plain']]);

            self::assertSame($fingerprint, $input->fingerprint(null, [$file]));
            $replay = $attachments->store($user, $course, $file, $purpose, $uploadId);
            self::assertSame($first->public_id, $replay->public_id);
            try {
                $attachments->store($user, $course, $file, $purpose, (string) Str::uuid());
                self::fail('A new Word upload must follow the current attachment types.');
            } catch (AttachmentUploadRejected $rejected) {
                self::assertSame('unsupported', $rejected->reason);
            }
            self::assertSame(1, AiInputAttachment::query()->count());
            self::assertCount(1, Storage::disk('local')->allFiles('ai_inputs'));
        } finally {
            unlink($path);
        }
    }

    public function test_chat_reports_full_staging_separately_from_reusing_an_upload_id(): void
    {
        Storage::fake('local');
        config(['projects.submission_disk' => 'local', 'openrouter.attachment_staging_max_files_per_user' => 1]);
        $user = $this->user();
        $course = $this->course();
        DB::table('course_access_plans')->where('course_id', $course->id)->update([
            'chat_attachments_enabled' => true,
            'chat_attachment_max_files' => 1,
        ]);
        $plan = $this->paidPlanTerms($course);
        $order = $this->order($user, $course, Order::PAYMENT_METHOD_WALLET_COINS, 4000, 4000);
        DB::table('course_enrollments')->insert([
            'user_id' => $user->id, 'course_id' => $course->id, 'order_id' => $order->id,
            'is_active' => true, 'access_granted_at' => now(), 'access_plan_id' => $plan['id'],
            'access_plan_snapshot' => json_encode($plan['snapshot'], JSON_THROW_ON_ERROR),
        ]);
        $this->actingAs($user, 'api')->withHeader('X-Rokn-Trainer-Flow', 'on-demand');
        $upload = fn (string $id, string $text) => $this->postJson("/api/v1/courses/{$course->id}/chat/attachments", [
            'client_upload_id' => $id,
            'attachment' => UploadedFile::fake()->createWithContent('notes.txt', $text),
        ]);

        $id = (string) Str::uuid();
        $upload($id, 'first attachment content')->assertSuccessful();
        $upload((string) Str::uuid(), 'second attachment content')->assertStatus(422)
            ->assertJsonPath('code', 'attachment_staging_limit_reached');
        $upload($id, 'changed attachment content')->assertConflict()->assertJsonPath('code', 'attachment_identity_conflict');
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
