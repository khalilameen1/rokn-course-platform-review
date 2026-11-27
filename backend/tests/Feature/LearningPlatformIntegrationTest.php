<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\CourseCompleted;
use App\Http\Requests\Admin\CourseRequest;
use App\Http\Resources\BaseCourseResource;
use App\Listeners\AwardLevelBadge;
use App\Models\AiInputAttachment;
use App\Models\AiUsageEvent;
use App\Models\Contact;
use App\Models\CourseAccessPlan;
use App\Models\CourseCode;
use App\Models\CourseGrantClaim;
use App\Models\Lesson;
use App\Models\LessonMediaState;
use App\Models\Order;
use App\Services\AiConsentService;
use App\Services\AiInputAttachmentService;
use App\Services\AiUsageSettlementService;
use App\Services\CourseAccessPlanService;
use App\Services\CourseCodeEligibilityService;
use App\Services\CourseEntitlementService;
use App\Services\CoursePlanAuthoringService;
use App\Services\LearningEvidenceService;
use App\Services\PaidAiCallExecutionService;
use App\Support\ContactEditorVersion;
use App\Support\CourseAccessPlanSnapshot;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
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

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_course_code_grant_cannot_consume_ai_but_paid_enrollment_can(bool $onDemand): void
    {
        $user = $this->user();
        if ($onDemand) {
            $this->withHeader('X-Rokn-Trainer-Flow', 'on-demand');
        } else {
            app(AiConsentService::class)->record($user, true);
        }
        $course = $this->course();
        $grantOrder = $this->order($user, $course, Order::PAYMENT_METHOD_COURSE_CODE, 0, 0);
        $grantCode = CourseCode::query()->create([
            'code' => 'GRANT-CHAT-'.$course->id,
            'type' => 'course',
            'course_id' => $course->id,
            'is_grant' => true,
            'is_active' => true,
            'max_uses' => 10,
        ]);
        $grantOrder->forceFill(['course_code_id' => $grantCode->id])->save();
        $enrollmentId = DB::table('course_enrollments')->insertGetId([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'order_id' => $grantOrder->id,
            'is_active' => true,
            'access_granted_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($user, 'api')
            ->postJson('/api/v1/courses/'.$course->id.'/chat', ['message' => 'اشرح الفكرة'])
            ->assertStatus(403)
            ->assertJsonPath('code', 'chat_upgrade_required');

        $paidOrder = $this->order($user, $course, Order::PAYMENT_METHOD_WALLET_COINS, 4000, 4000);
        $plan = $this->paidPlanTerms($course);
        DB::table('course_enrollments')->where('id', $enrollmentId)->update([
            'order_id' => $paidOrder->id,
            'access_plan_id' => $plan['id'],
            'access_plan_snapshot' => json_encode($plan['snapshot'], JSON_THROW_ON_ERROR),
        ]);
        config()->set('openrouter.api_key', 'test-key');
        config()->set('openrouter.default_model', 'test/model');
        config()->set('openrouter.allowed_models', ['test/model']);
        Http::fake([
            '*' => Http::response(['choices' => [['message' => ['content' => 'الإجابة المختصرة']]]], 200),
        ]);

        $requestId = (string) Str::uuid();
        $this->actingAs($user, 'api')
            ->postJson('/api/v1/courses/'.$course->id.'/chat', [
                'message' => 'اشرح الفكرة',
                'client_request_id' => $requestId,
            ])
            ->assertOk()
            ->assertJsonPath('code', 'chat_answer_in_progress');
        $this->actingAs($user, 'api')
            ->postJson('/api/v1/courses/'.$course->id.'/chat', [
                'message' => 'اشرح الفكرة',
                'client_request_id' => $requestId,
            ])
            ->assertOk()
            ->assertJsonPath('data.message', 'الإجابة المختصرة');
        Http::assertSentCount(1);
    }

    public function test_course_details_entitlement_marks_grants_and_paid_access_authoritatively(): void
    {
        $user = $this->user();
        $course = $this->course(['ai_model_type' => 'test/model']);
        $grantOrder = $this->order($user, $course, Order::PAYMENT_METHOD_COURSE_CODE, 0, 0);
        $grantCode = CourseCode::query()->create([
            'code' => 'GRANT-DETAILS-'.$course->id,
            'type' => 'course',
            'course_id' => $course->id,
            'is_grant' => true,
            'is_active' => true,
            'max_uses' => 10,
        ]);
        $grantOrder->forceFill(['course_code_id' => $grantCode->id])->save();
        DB::table('course_enrollments')->insert([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'order_id' => $grantOrder->id,
            'is_active' => true,
            'access_granted_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $access = app(CourseEntitlementService::class)->entitlementFor($user->id, $course->id);
        self::assertSame('scholarship', $access['access_type']);
        self::assertFalse($access['chat_available']);

        $grantPayload = (new BaseCourseResource($course))
            ->withEntitlement($access['access_type'], $access['chat_available'])
            ->resolve();
        self::assertSame('scholarship', $grantPayload['access_type']);
        self::assertFalse($grantPayload['chat_available']);
        self::assertFalse($grantPayload['metadata']['chat_available']);
        self::assertSame(0, $access['chat_message_limit']);

        $paidOrder = $this->order($user, $course, Order::PAYMENT_METHOD_WALLET_COINS, 4000, 4000);
        $plan = $this->paidPlanTerms($course);
        DB::table('course_enrollments')->where('user_id', $user->id)->update([
            'order_id' => $paidOrder->id,
            'access_plan_id' => $plan['id'],
            'access_plan_snapshot' => json_encode($plan['snapshot'], JSON_THROW_ON_ERROR),
        ]);

        $paidAccess = app(CourseEntitlementService::class)->entitlementFor($user->id, $course->id);
        self::assertSame('paid', $paidAccess['access_type']);
        self::assertTrue($paidAccess['chat_available']);
        self::assertSame(25, $paidAccess['chat_message_limit']);

        $course->update(['ai_chat_enabled' => false]);
        $disabledAccess = app(CourseEntitlementService::class)->entitlementFor($user->id, $course->id);
        self::assertSame('paid', $disabledAccess['access_type']);
        // Legacy per-course switches cannot rewrite an immutable purchased
        // tier. Variable-cost provenance and the plan receipt are authoritative.
        self::assertTrue($disabledAccess['chat_available']);

        $freeUser = $this->user(['email' => 'free@example.com']);
        $freeCourse = $this->course(['price' => 0]);
        $freeOrder = $this->order($freeUser, $freeCourse, Order::PAYMENT_METHOD_WALLET_COINS, 0, 0);
        DB::table('course_enrollments')->insert([
            'user_id' => $freeUser->id,
            'course_id' => $freeCourse->id,
            'order_id' => $freeOrder->id,
            'is_active' => true,
            'access_granted_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $freeAccess = app(CourseEntitlementService::class)->entitlementFor($freeUser->id, $freeCourse->id);
        self::assertSame('free', $freeAccess['access_type']);
        self::assertFalse($freeAccess['chat_available']);
        self::assertSame(0, $freeAccess['chat_message_limit']);
    }

    public function test_global_ai_policy_rewrites_the_complete_offer_contract_atomically(): void
    {
        $course = $this->course();
        $plan = CourseAccessPlan::query()
            ->where('course_id', $course->id)
            ->where('code', CourseAccessPlan::GUIDED)
            ->firstOrFail();
        $originalPrice = (int) $plan->price_coins;

        app(CoursePlanAuthoringService::class)->syncGlobalAiPolicy([
            'guided' => [
                'chat_enabled' => false,
                'chat_message_limit' => 0,
                'chat_attachments_enabled' => false,
                'project_feedback_level' => 'report',
                'project_followup_message_limit' => 0,
            ],
        ]);

        $plan->refresh();
        self::assertSame($originalPrice, (int) $plan->price_coins);
        self::assertFalse((bool) $plan->chat_enabled);
        self::assertSame(0, (int) $plan->chat_message_limit);
        self::assertSame(0, (int) $plan->chat_token_budget);
        self::assertSame('0.000000', (string) $plan->ai_budget_usd);
        self::assertSame(CourseAccessPlan::FEEDBACK_REPORT, $plan->project_feedback_level);
        self::assertGreaterThan(0, (int) $plan->project_feedback_token_budget);
        self::assertSame(0, (int) $plan->project_followup_message_limit);
        self::assertFalse((bool) $plan->project_followup_attachments_enabled);

        $snapshot = app(CourseAccessPlanService::class)->snapshot($plan);
        CourseAccessPlanSnapshot::assertValidForPlan((int) $plan->id, $snapshot);
    }

    public function test_paid_ai_boundaries_reject_a_different_active_user(): void
    {
        $owner = $this->user();
        $other = $this->user();
        $course = $this->course();
        $event = AiUsageEvent::query()->create([
            'request_id' => (string) Str::uuid(),
            'enrollment_id' => 9001,
            'user_id' => $owner->id,
            'course_id' => $course->id,
            'feature' => 'course_chat',
            'status' => 'reserved',
            'reserved_tokens' => 100,
            'reserved_cost_usd' => 0.01,
            'reservation_expires_at' => now()->addMinute(),
        ]);
        $calls = app(PaidAiCallExecutionService::class);

        self::assertSame(
            PaidAiCallExecutionService::TERMINAL,
            $calls->beginForActiveUser($event, 'misrouted-worker', (int) $other->id)
        );
        self::assertNull(data_get($event->fresh()->metadata, 'provider_call_state'));
        self::assertSame(
            PaidAiCallExecutionService::TERMINAL,
            $calls->landSuccessfulResultForActiveUser(
                $event,
                'misrouted-worker',
                (int) $other->id,
                ['message' => 'must not land']
            )
        );
        self::assertSame('reserved', $event->fresh()->status);
        self::assertSame(
            AiUsageSettlementService::SETTLEMENT_TERMINAL_CONFLICT,
            app(AiUsageSettlementService::class)->settleForActiveUser(
                $event,
                ['message' => 'must not settle'],
                (int) $other->id
            )
        );
        self::assertSame('reserved', $event->fresh()->status);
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

    public function test_verified_institution_email_can_receive_only_one_course_grant(): void
    {
        $user = $this->user(['email' => 'student@college.edu', 'email_verified_at' => now()]);
        $first = CourseCode::query()->create([
            'code' => 'COLLEGE-ONE',
            'type' => 'course',
            'max_uses' => 100,
            'is_active' => true,
            'allowed_email_domains' => ['college.edu'],
        ]);
        $second = CourseCode::query()->create([
            'code' => 'COLLEGE-TWO',
            'type' => 'course',
            'max_uses' => 100,
            'is_active' => true,
            'allowed_email_domains' => ['college.edu'],
        ]);
        DB::table('course_code_usages')->insert([
            'course_code_id' => $first->id,
            'user_id' => $user->id,
            'used_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('course_grant_claims')->insert([
            'user_id' => $user->id,
            'normalized_email_hash' => CourseGrantClaim::emailHash($user->email),
            'email_hint' => CourseGrantClaim::emailHint($user->email),
            'course_code_id' => $first->id,
            'course_id' => 1,
            'status' => CourseGrantClaim::STATUS_ACTIVE,
            'claimed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $eligibility = app(CourseCodeEligibilityService::class);
        self::assertTrue($eligibility->hasReachedGrantLimit($second, $user));
        self::assertNotNull($eligibility->rejectionFor($second, $user));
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
