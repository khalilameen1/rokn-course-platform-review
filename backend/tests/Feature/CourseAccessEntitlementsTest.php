<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Resources\BaseCourseResource;
use App\Models\AiUsageEvent;
use App\Models\CourseAccessPlan;
use App\Models\CourseCode;
use App\Models\CourseGrantClaim;
use App\Models\Order;
use App\Services\AiConsentService;
use App\Services\AiUsageSettlementService;
use App\Services\CourseAccessPlanService;
use App\Services\CourseCodeEligibilityService;
use App\Services\CourseEntitlementService;
use App\Services\CoursePlanAuthoringService;
use App\Services\PaidAiCallExecutionService;
use App\Support\CourseAccessPlanSnapshot;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\LearningPlatformTestCase;

final class CourseAccessEntitlementsTest extends LearningPlatformTestCase
{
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
        self::assertNotNull($eligibility->assess($second, $user, null)['rejection']);
    }
}
