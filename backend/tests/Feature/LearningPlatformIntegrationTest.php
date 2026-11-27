<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\CourseCompleted;
use App\Http\Requests\Admin\CourseRequest;
use App\Listeners\AwardLevelBadge;
use App\Models\AiInputAttachment;
use App\Models\Contact;
use App\Models\Lesson;
use App\Models\LessonMediaState;
use App\Services\AiInputAttachmentService;
use App\Services\LearningEvidenceService;
use App\Support\ContactEditorVersion;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Tests\Support\LearningPlatformTestCase;

final class LearningPlatformIntegrationTest extends LearningPlatformTestCase
{
    public function test_client_duration_cannot_create_or_lower_the_completion_threshold(): void
    {
        $lesson = new Lesson(['duration_minutes' => null]);
        config()->set('learning_evidence.minimum_verified_seconds', 20);
        config()->set('learning_evidence.required_fraction', 0.80);

        $service = app(LearningEvidenceService::class);
        self::assertNull($service->requiredSeconds($lesson, 1));

        $lesson->duration_minutes = 1;
        $mediaState = new LessonMediaState([
            'duration_seconds' => 60,
        ]);
        $mediaState->exists = true;
        $lesson->setRelation('mediaState', $mediaState);
        self::assertSame(48, $service->requiredSeconds($lesson, 1));
        self::assertSame(48, $service->requiredSeconds($lesson, 3600));
    }

    public function test_badge_course_requires_an_existing_level(): void
    {
        $rules = (new CourseRequest)->rules();
        $missing = Validator::make([
            'name_ar' => 'كورس شارات',
            'awards_badge' => 1,
            'badge_track' => 'professional',
            'certificate_text_template_key' => 'completion',
        ], $rules);
        self::assertTrue($missing->errors()->has('level_id'));

        $invalid = Validator::make([
            'name_ar' => 'كورس شارات',
            'awards_badge' => 1,
            'badge_track' => 'professional',
            'level_id' => 999999,
            'certificate_text_template_key' => 'completion',
        ], $rules);
        self::assertTrue($invalid->errors()->has('level_id'));

        $levelId = DB::table('levels')->insertGetId([
            'name_ar' => 'مبتدئ',
            'name_en' => 'Beginner',
            'order' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $valid = Validator::make([
            'name_ar' => 'كورس شارات',
            'awards_badge' => 1,
            'badge_track' => 'professional',
            'level_id' => $levelId,
            'certificate_text_template_key' => 'completion',
        ], $rules);
        self::assertFalse($valid->fails());
    }

    public function test_public_deletion_request_is_typed_and_cannot_spoof_resolution_audit(): void
    {
        $this->post('/account-deletion', [
            'name' => 'Deletion Test',
            'email' => '  Delete.Me@Example.COM ',
            'phone' => '+201000000000',
            'reason' => 'لم أعد أستخدم الحساب',
            'confirm' => '1',
            'resolution_status' => Contact::RESOLUTION_FULFILLED,
            'resolved_by' => 999,
            'resolution_metadata' => ['spoofed' => true],
        ])->assertRedirect(route('account-deletion.show'));

        $contact = Contact::query()->latest('id')->firstOrFail();
        self::assertSame('delete.me@example.com', $contact->email);
        self::assertSame(Contact::TYPE_ACCOUNT_DELETION, $contact->request_type);
        self::assertFalse($contact->read);
        self::assertSame(Contact::RESOLUTION_PENDING, $contact->resolution_status);
        self::assertNull($contact->resolved_by);
        self::assertNull($contact->resolution_metadata);

        $ordinary = Contact::create([
            'name' => 'Ordinary Contact',
            'email' => 'ordinary@example.com',
            'phone' => '201000000001',
            'message' => 'A sufficiently long message',
            'request_type' => Contact::TYPE_ACCOUNT_DELETION,
            'resolution_status' => Contact::RESOLUTION_FULFILLED,
        ]);
        self::assertNull($ordinary->request_type);
        self::assertNull($ordinary->resolution_status);
    }

    public function test_admin_cannot_delete_account_deletion_request_audit_record(): void
    {
        $admin = $this->user(['role' => 'admin']);
        $contact = new Contact;
        $contact->forceFill([
            'name' => 'Deletion Test',
            'email' => 'delete.audit@example.com',
            'phone' => '-',
            'message' => "[ACCOUNT_DELETION_REQUEST]\nReference: DEL-TEST",
            'read' => false,
            'request_type' => Contact::TYPE_ACCOUNT_DELETION,
        ])->save();

        $this->actingAs($admin)
            ->from(route('admin.contacts.show', $contact))
            ->delete(route('admin.contacts.destroy', $contact), [
                'editor_version' => ContactEditorVersion::for($contact),
            ])
            ->assertRedirect(route('admin.contacts.show', $contact))
            ->assertSessionHasErrors(['editor_version' => 'لا يمكن حذف سجل طلب حذف حساب']);

        $this->assertDatabaseHas('contacts', [
            'id' => $contact->id,
            'request_type' => Contact::TYPE_ACCOUNT_DELETION,
        ]);
    }

    public function test_admin_can_process_and_close_deletion_request_without_deleting_account(): void
    {
        $admin = $this->user(['role' => 'admin']);
        $account = $this->user(['email' => 'owner@example.com']);
        $contact = new Contact;
        $contact->forceFill([
            'name' => 'Owner',
            'email' => 'owner@example.com',
            'phone' => '-',
            'message' => "[ACCOUNT_DELETION_REQUEST]\nReference: DEL-WORKFLOW",
            'read' => false,
            'request_type' => Contact::TYPE_ACCOUNT_DELETION,
            'resolution_status' => Contact::RESOLUTION_PENDING,
        ])->save();

        $this->actingAs($admin)
            ->from(route('admin.contacts.show', $contact))
            ->post(route('admin.contacts.processing', $contact), [
                'editor_version' => ContactEditorVersion::for($contact),
            ])
            ->assertRedirect(route('admin.contacts.show', $contact))->assertSessionHasNoErrors();
        self::assertSame(Contact::RESOLUTION_PROCESSING, $contact->fresh()->resolution_status);

        $this->actingAs($admin)
            ->from(route('admin.contacts.show', $contact))
            ->post(route('admin.contacts.close-deletion-request', $contact), [
                'editor_version' => ContactEditorVersion::for($contact->fresh()),
                'outcome' => 'duplicate',
                'resolution_note' => 'تم ربطه بالطلب الأصلي.',
                'confirm_close' => '1',
            ])
            ->assertRedirect(route('admin.contacts.show', $contact))->assertSessionHasNoErrors();

        $contact->refresh();
        self::assertSame(Contact::RESOLUTION_CLOSED, $contact->resolution_status);
        self::assertSame($admin->id, $contact->resolved_by);
        self::assertSame($account->id, $contact->resolved_user_id);
        self::assertSame('duplicate', data_get($contact->resolution_metadata, 'outcome'));
        self::assertNotNull($contact->resolved_at);
        $this->assertDatabaseHas('users', ['id' => $account->id, 'email' => 'owner@example.com']);
    }

    public function test_admin_cannot_claim_self_service_deletion_while_matching_account_exists(): void
    {
        $admin = $this->user(['role' => 'admin']);
        $account = $this->user(['email' => 'still-active@example.com']);
        $contact = new Contact;
        $contact->forceFill([
            'name' => 'Owner',
            'email' => $account->email,
            'phone' => '-',
            'message' => "[ACCOUNT_DELETION_REQUEST]\nReference: DEL-GUARD",
            'read' => false,
            'request_type' => Contact::TYPE_ACCOUNT_DELETION,
            'resolution_status' => Contact::RESOLUTION_PROCESSING,
        ])->save();

        $this->actingAs($admin)
            ->from(route('admin.contacts.show', $contact))
            ->post(route('admin.contacts.close-deletion-request', $contact), [
                'editor_version' => ContactEditorVersion::for($contact),
                'outcome' => 'self_service_completed',
                'confirm_close' => '1',
            ])
            ->assertRedirect(route('admin.contacts.show', $contact))
            ->assertSessionHasErrors(['outcome' => 'الحساب المطابق ما زال موجودًا']);

        self::assertSame(Contact::RESOLUTION_PROCESSING, $contact->fresh()->resolution_status);
        $this->assertDatabaseHas('users', ['id' => $account->id, 'email' => 'still-active@example.com']);
    }

    public function test_social_completion_rejects_untrusted_provider_and_consumes_code_once(): void
    {
        $code = str_repeat('a', 64);
        $verifier = str_repeat('v', 64);
        $challenge = rtrim(strtr(
            base64_encode(hash('sha256', $verifier, true)),
            '+/',
            '-_'
        ), '=');
        DB::table('social_oauth_attempts')->insert([
            'state_hash' => hash('sha256', 'state-'.$code),
            'completion_hash' => hash('sha256', $code),
            'provider' => 'untrusted-provider',
            'encrypted_token' => Crypt::encryptString('provider-token'),
            'code_challenge' => $challenge,
            'return_to' => 'rokn://auth',
            'state_expires_at' => now()->addMinute(),
            'completion_expires_at' => now()->addMinute(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->postJson('/api/v1/social-auth/complete', [
            'code' => $code,
            'code_verifier' => $verifier,
        ])
            ->assertStatus(410)
            ->assertJsonPath('code', 'social_login_expired');
        self::assertNotNull(DB::table('social_oauth_attempts')
            ->where('completion_hash', hash('sha256', $code))
            ->value('completion_consumed_at'));
    }

    public function test_same_level_can_be_awarded_once_per_course_without_silent_duplicates(): void
    {
        $user = $this->user();
        $levelId = DB::table('levels')->insertGetId([
            'name_ar' => 'Junior',
            'name_en' => 'Junior',
            'order' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $first = $this->course(['level_id' => $levelId, 'awards_badge' => true, 'badge_track' => 'freelance']);
        $second = $this->course(['level_id' => $levelId, 'awards_badge' => true, 'badge_track' => 'professional']);
        $listener = new AwardLevelBadge;

        $listener->handle(new CourseCompleted($user, $first));
        $listener->handle(new CourseCompleted($user, $first));
        $listener->handle(new CourseCompleted($user, $second));

        self::assertSame(2, DB::table('user_level')->where('user_id', $user->id)->count());
        $this->assertDatabaseHas('user_level', ['user_id' => $user->id, 'course_id' => $first->id]);
        $this->assertDatabaseHas('user_level', ['user_id' => $user->id, 'course_id' => $second->id]);
    }

    public function test_badges_are_never_inferred_without_the_explicit_course_policy(): void
    {
        $user = $this->user();
        $levelId = DB::table('levels')->insertGetId([
            'name_ar' => 'متقدم',
            'name_en' => 'Advanced',
            'order' => 2,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $disabled = $this->course([
            'name_ar' => 'كورس نظري بلا درع',
            'level_id' => $levelId,
            'awards_badge' => false,
            'badge_track' => 'professional',
        ]);
        $missingTrack = $this->course([
            'name_ar' => 'كورس بلا مسار مهني',
            'level_id' => $levelId,
            'awards_badge' => true,
            'badge_track' => null,
        ]);
        $listener = new AwardLevelBadge;

        $listener->handle(new CourseCompleted($user, $disabled));
        $listener->handle(new CourseCompleted($user, $missingTrack));

        self::assertSame(0, DB::table('user_level')->where('user_id', $user->id)->count());
    }

    public function test_guest_catalogue_is_real_and_bounded(): void
    {
        $classificationId = DB::table('classifications')->insertGetId([
            'name_ar' => 'الأكثر مشاهدة',
            'name_en' => 'Most watched',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        for ($index = 1; $index <= 16; $index++) {
            $course = $this->course(['name_ar' => 'كورس '.$index, 'is_main_course' => $index === 1]);
            DB::table('classification_course')->insert([
                'classification_id' => $classificationId,
                'course_id' => $course->id,
            ]);
            DB::table('course_sections')->insert([
                'course_id' => $course->id,
                'sectionable_type' => null,
                'sectionable_id' => null,
                'section_type' => 'project',
                'title_ar' => 'مشروع',
                'order' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $response = $this->withHeader('Accept-Language', 'ar')
            ->getJson('/api/v1/courses/list?per_page=15')
            ->assertOk()
            ->assertJsonPath('success', true);

        self::assertCount(15, $response->json('data.courses'));
    }

    public function test_public_course_list_includes_published_and_announced_coming_soon_only(): void
    {
        $published = $this->course(['name_ar' => 'منشور']);
        DB::table('course_sections')->insert([
            'course_id' => $published->id,
            'section_type' => 'project',
            'title' => 'مشروع',
            'title_ar' => 'مشروع',
            'order' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $announced = $this->course([
            'name_ar' => 'قريبًا ومُعلن',
            'is_coming_soon' => true,
            'is_catalog_visible' => true,
        ]);
        $hiddenDraft = $this->course([
            'name_ar' => 'مسودة داخلية',
            'is_coming_soon' => true,
            'is_catalog_visible' => false,
        ]);

        $response = $this->getJson('/api/v1/courses/list?per_page=50')
            ->assertOk()
            ->assertJsonPath('success', true);

        $ids = collect($response->json('data.courses'))->pluck('id')->map(fn ($id) => (int) $id);
        self::assertTrue($ids->contains($published->id));
        self::assertTrue($ids->contains($announced->id));
        self::assertFalse($ids->contains($hiddenDraft->id));
    }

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
