<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Middleware\AppFrontNameSpace;
use App\Models\Course;
use App\Models\CourseAccessPlan;
use App\Models\CourseEnrollment;
use App\Models\CourseModule;
use App\Models\CourseSection;
use App\Models\Order;
use App\Models\Project;
use App\Models\ProjectFeedbackMessage;
use App\Models\ProjectFeedbackThread;
use App\Models\ProjectSubmission;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\AiConsentService;
use App\Services\CourseAccessPlanService;
use App\Services\ProjectSubmissionPresenter;
use App\Support\ProjectSubmissionEvaluationSnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

final class CourseResourceProjectSubmissionContractTest extends TestCase
{
    use RefreshDatabase;

    public function test_course_map_exposes_the_canonical_submission_summary_without_transcript_loading(): void
    {
        Bus::fake();
        Http::preventStrayRequests();
        $this->withoutMiddleware([AppFrontNameSpace::class]);
        [$user, $course, $project, $submission] = $this->reportedSubmission();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $response = $this->actingAs($user, 'api')
            ->getJson("/api/v1/courses/{$course->id}/details")
            ->assertOk();
        $queries = collect(DB::getQueryLog())->pluck('query')->implode("\n");
        DB::disableQueryLog();

        $section = collect($response->json('data.modules.0.sections'))
            ->firstWhere('content_id', $project->id);
        self::assertIsArray($section);
        $summary = data_get($section, 'content.latest_submission');
        self::assertIsArray($summary);
        self::assertSame($submission->public_id, $summary['id']);
        foreach ([
            'submission_status', 'can_submit', 'can_continue', 'feedback_level', 'report_enabled',
            'report_status', 'reply_enabled', 'can_reply', 'feedback', 'poll_after_seconds',
        ] as $field) {
            self::assertArrayHasKey($field, $summary, $field);
        }
        self::assertTrue($summary['can_continue']);
        self::assertFalse($summary['can_submit']);
        self::assertSame('أتممت المشروع', $summary['feedback']);
        // Only the canonical fields are published; no legacy aliases.
        foreach (['passed', 'can_resubmit', 'needs_resubmission', 'provisional', 'authoritative', 'is_reviewing'] as $alias) {
            self::assertArrayNotHasKey($alias, $summary, $alias);
        }
        // The course map carries the thread summary, never the transcript.
        self::assertSame([], data_get($summary, 'feedback_thread.messages', []));
        self::assertStringNotContainsString('تقرير المشروع الكامل', (string) $response->getContent());
        self::assertMatchesRegularExpression('/from\s+"project_feedback_threads"/i', $queries);
        self::assertSame('ready', $summary['report_status']);
        self::assertStringContainsString('published_initial_report_exists', $queries);
        self::assertDoesNotMatchRegularExpression('/^select\s+\*\s+from\s+"project_feedback_messages"/im', $queries);
    }

    public function test_the_map_and_submission_keep_a_published_report_without_new_generation_rights(): void
    {
        Bus::fake();
        Http::preventStrayRequests();
        $this->withoutMiddleware([AppFrontNameSpace::class]);
        [$user, $course, , $submission] = $this->reportedSubmission();
        $submission->forceFill(['evaluation_snapshot' => null])->save();
        $thread = $submission->feedbackThread;
        $this->actingAs($user, 'api');
        app(AiConsentService::class)->record($user, true);

        $threadPath = "/api/v1/project-feedback-threads/{$thread->public_id}";
        $submissionPath = "/api/v1/project-submissions/{$submission->public_id}";
        $outlinePath = "/api/v1/courses/{$course->id}/details";
        $summary = 'data.modules.0.sections.0.content.latest_submission';

        $this->getJson($threadPath)->assertOk()
            ->assertJsonPath('data.report_status', 'ready')
            ->assertJsonPath('data.messages.0.text', 'تقرير المشروع الكامل');
        $this->getJson($submissionPath)->assertOk()
            ->assertJsonPath('data.report_enabled', true)
            ->assertJsonPath('data.report_status', 'ready')
            ->assertJsonPath('data.feedback_level', 'report')
            ->assertJsonPath('data.feedback_thread.messages.0.text', 'تقرير المشروع الكامل');
        $this->getJson($outlinePath)->assertOk()
            ->assertJsonPath($summary.'.report_status', 'ready')
            ->assertJsonPath($summary.'.feedback_thread.id', $thread->public_id)
            ->assertJsonPath($summary.'.feedback_thread.messages', []);
        $this->postJson($submissionPath.'/report/retry')
            ->assertStatus(409)
            ->assertJsonPath('code', 'project_report_retry_unavailable');

        $thread->update(['status' => 'failed']);
        $thread->messages()->update([
            'status' => ProjectFeedbackMessage::FAILED,
            'body' => null,
        ]);
        $this->getJson($threadPath)->assertOk()
            ->assertJsonPath('data.report_status', 'not_included');
        $this->getJson($submissionPath)->assertOk()
            ->assertJsonPath('data.report_status', 'not_included')
            ->assertJsonPath('data.can_retry_report', false);
        Bus::assertNothingDispatched();
        Http::assertNothingSent();
    }

    public function test_blank_completed_report_keeps_the_submission_waiting_until_the_report_is_readable(): void
    {
        Bus::fake();
        Http::preventStrayRequests();
        $this->withoutMiddleware([AppFrontNameSpace::class]);
        [$user, $course, , $submission] = $this->reportedSubmission();
        $thread = $submission->feedbackThread;
        $report = $thread->initialReport;
        $body = $report->body;
        $report->update(['body' => " \t\n "]);
        $this->actingAs($user, 'api');
        $submissionPath = "/api/v1/project-submissions/{$submission->public_id}";
        $threadPath = "/api/v1/project-feedback-threads/{$thread->public_id}";
        $outlinePath = "/api/v1/courses/{$course->id}/details";
        $summary = 'data.modules.0.sections.0.content.latest_submission';

        $this->getJson($submissionPath)->assertOk()
            ->assertJsonPath('data.report_status', 'queued')
            ->assertJsonPath('data.poll_after_seconds', 3);
        $this->getJson($threadPath)->assertOk()
            ->assertJsonPath('data.report_status', 'queued');
        $this->getJson($outlinePath)->assertOk()
            ->assertJsonPath($summary.'.report_status', 'queued')
            ->assertJsonPath($summary.'.poll_after_seconds', 3);

        $report->update(['body' => $body]);
        $this->getJson($submissionPath)->assertOk()
            ->assertJsonPath('data.report_status', 'ready')
            ->assertJsonPath('data.poll_after_seconds', null)
            ->assertJsonPath('data.feedback_thread.messages.0.text', $body);
        $this->getJson($threadPath)->assertOk()
            ->assertJsonPath('data.report_status', 'ready')
            ->assertJsonPath('data.messages.0.text', $body);
        $this->getJson($outlinePath)->assertOk()
            ->assertJsonPath($summary.'.report_status', 'ready')
            ->assertJsonPath($summary.'.feedback_thread.messages', []);
        Http::assertNothingSent();
    }

    public function test_course_map_reuses_the_enrollments_financial_check_for_ready_reports(): void
    {
        Bus::fake();
        Http::preventStrayRequests();
        $this->withoutMiddleware([AppFrontNameSpace::class]);
        [$user, $course, $project, $submission] = $this->reportedSubmission(discussionEnabled: true);
        $this->actingAs($user, 'api');
        $url = "/api/v1/courses/{$course->id}/details";
        $financialReads = static fn (): int => collect(DB::getQueryLog())->filter(
            fn (array $entry): bool => preg_match('/from\s+["`]?financial_anomalies\b/i', $entry['query']) === 1
        )->count();

        DB::enableQueryLog();
        try {
            DB::flushQueryLog();
            $this->getJson($url)->assertOk()
                ->assertJsonPath('data.modules.0.sections.0.content.latest_submission.can_reply', true);
            $originalReads = $financialReads();
            self::assertGreaterThan(0, $originalReads);

            $originalSection = CourseSection::query()->where('course_id', $course->id)->sole();
            $secondProject = Project::factory()->create([
                'requirements_text_ar' => $project->requirements_text_ar,
                'requirements_text_en' => $project->requirements_text_en,
            ]);
            $secondSection = $originalSection->replicate();
            $secondSection->forceFill(['sectionable_id' => $secondProject->id, 'order' => 2])->save();
            $thread = $submission->feedbackThread;
            $enrollment = $thread->enrollment;
            $secondSubmission = $submission->replicate(['public_id', 'idempotency_key']);
            $secondSubmission->forceFill([
                'public_id' => (string) Str::uuid(),
                'project_id' => $secondProject->id,
                'idempotency_key' => (string) Str::uuid(),
                'evaluation_snapshot' => ProjectSubmissionEvaluationSnapshot::capture(
                    $secondProject, $secondSection, $enrollment, $enrollment->access_plan_snapshot
                ),
            ])->save();
            $secondThread = $thread->replicate(['public_id', 'submission_id']);
            $secondThread->forceFill([
                'public_id' => (string) Str::uuid(),
                'project_id' => $secondProject->id,
                'submission_id' => $secondSubmission->id,
            ])->save();

            DB::flushQueryLog();
            $this->getJson($url)->assertOk()
                ->assertJsonPath('data.modules.0.sections.0.content.latest_submission.can_reply', true)
                ->assertJsonPath('data.modules.0.sections.1.content.latest_submission.can_reply', true);
            self::assertSame($originalReads, $financialReads());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }

    public function test_course_map_and_full_thread_follow_report_state_changes_with_the_same_reply_entitlement(): void
    {
        Bus::fake();
        Http::preventStrayRequests();
        $this->withoutMiddleware([AppFrontNameSpace::class]);
        [$user, $course, $project, $submission] = $this->reportedSubmission(discussionEnabled: true);
        $this->actingAs($user, 'api');
        $thread = $submission->feedbackThread;

        foreach (['ready' => true, 'processing' => false, 'failed' => false] as $status => $canReply) {
            $thread->update(['status' => $status]);
            $map = $this->getJson("/api/v1/courses/{$course->id}/details")->assertOk();
            $summary = $map->json('data.modules.0.sections.0.content.latest_submission');
            $full = app(ProjectSubmissionPresenter::class)->present($submission->fresh());
            self::assertSame($canReply, $summary['can_reply'], $status);
            self::assertSame($canReply, $full['can_reply'], $status);
            self::assertSame($full['report_status'], $summary['report_status'], $status);
            self::assertSame([], $summary['feedback_thread']['messages']);
        }
        Http::assertNothingSent();
    }

    // An existing report uses the current reply capability after a plan upgrade:
    // ProjectSubmissionPresenterUpgradeTest::test_report_submission_exposes_current_enhanced_reply_capability_after_paid_upgrade
    // and ::test_report_submission_without_upgrade_stays_report_only (both assert feedback_level,
    // can_reply and reply_enabled with and without the transcript).

    /** @return array{0:User,1:Course,2:Project,3:ProjectSubmission} */
    private function reportedSubmission(bool $discussionEnabled = false): array
    {
        $user = new User;
        $user->forceFill(['name' => 'Map learner', 'email' => Str::uuid().'@test.rokn',
            'password' => bcrypt('test'), 'active' => true, 'role' => 'client'])->save();
        $course = new Course;
        $course->forceFill([
            'tenant_id' => 1, 'name_ar' => 'كورس الخريطة', 'price' => 400,
            'is_coming_soon' => false, 'is_catalog_visible' => true,
            'authoring_version' => 1, 'last_published_authoring_version' => 1, 'published_at' => now(),
        ])->save();
        $project = Project::factory()->create(['requirements_text_ar' => 'صمم شعار شجرة', 'requirements_text_en' => 'Draw a tree']);
        $module = CourseModule::query()->create(['course_id' => $course->id, 'title_ar' => 'الوحدة', 'order' => 1]);
        $section = CourseSection::factory()->project()->create(['course_id' => $course->id, 'module_id' => $module->id,
            'sectionable_type' => Project::class, 'sectionable_id' => $project->id, 'order' => 1]);
        $plan = CourseAccessPlan::query()->create(['course_id' => $course->id, 'code' => 'guided',
            'name_ar' => 'تعلم', 'price_coins' => 400, 'minimum_paid_coins' => 100, 'is_active' => true,
            'project_feedback_level' => $discussionEnabled ? 'enhanced' : 'report',
            'max_output_tokens' => 320, 'project_feedback_token_budget' => 4000,
            'project_feedback_budget_usd' => '.200000', 'project_feedback_reserve_usd' => '.020000',
            'project_followup_message_limit' => $discussionEnabled ? 10 : 0,
            'project_followup_token_budget' => $discussionEnabled ? 4000 : 0,
            'project_followup_budget_usd' => $discussionEnabled ? '.200000' : '0',
            'project_followup_reserve_usd' => $discussionEnabled ? '.020000' : '0']);
        $terms = app(CourseAccessPlanService::class)->snapshot($plan->fresh());
        $order = Order::query()->create(['user_id' => $user->id, 'course_id' => $course->id,
            'access_plan_id' => $plan->id, 'access_plan_snapshot' => $terms,
            'payment_method' => Order::PAYMENT_METHOD_WALLET_COINS, 'amount' => 400,
            'final_amount' => 400, 'total_coins' => 400, 'paid_coins' => 400, 'reward_coins' => 0,
            'status' => Order::STATUS_APPROVED, 'financial_status' => Order::FINANCIAL_SETTLED, 'approved_at' => now()]);
        $transaction = WalletTransaction::query()->create(['public_id' => (string) Str::uuid(),
            'user_id' => $user->id, 'direction' => 'debit', 'category' => 'course_purchase', 'bucket' => 'paid',
            'amount' => 400, 'paid_amount' => 400, 'reward_amount' => 0, 'balance_after' => 0,
            'paid_balance_after' => 0, 'reward_balance_after' => 0, 'source_type' => Course::class,
            'source_id' => $course->id, 'idempotency_key' => 'course-map-test:'.$order->id,
            'metadata' => ['order_id' => $order->id], 'occurred_at' => now()]);
        $order->forceFill(['wallet_transaction_id' => $transaction->id])->save();
        $enrollment = new CourseEnrollment;
        $enrollment->forceFill(['tenant_id' => 1, 'user_id' => $user->id, 'course_id' => $course->id,
            'order_id' => $order->id, 'access_plan_id' => $plan->id, 'access_plan_snapshot' => $terms,
            'is_active' => true, 'enrolled_at' => now(), 'access_granted_at' => now()])->save();
        $submission = ProjectSubmission::query()->create(['public_id' => (string) Str::uuid(),
            'user_id' => $user->id, 'project_id' => $project->id, 'idempotency_key' => (string) Str::uuid(),
            'submission_text' => 'محاولة مكتملة', 'submission_metadata' => ['ai_feedback' => ['status' => 'completed']],
            'evaluation_snapshot' => ProjectSubmissionEvaluationSnapshot::capture($project, $section, $enrollment, $terms),
            'effort_status' => ProjectSubmission::EFFORT_VALID, 'review_status' => ProjectSubmission::STATUS_PASSED,
            'review_source' => 'ai', 'score' => 85, 'feedback' => 'أتممت المشروع',
            'submitted_at' => now(), 'reviewed_at' => now()]);
        $thread = ProjectFeedbackThread::query()->create(['public_id' => (string) Str::uuid(),
            'submission_id' => $submission->id, 'user_id' => $user->id, 'course_id' => $course->id,
            'project_id' => $project->id, 'enrollment_id' => $enrollment->id, 'access_plan_id' => $plan->id,
            'status' => 'ready']);
        ProjectFeedbackMessage::query()->create(['public_id' => (string) Str::uuid(), 'thread_id' => $thread->id,
            'role' => 'assistant', 'client_request_id' => 'report:'.$submission->public_id,
            'status' => ProjectFeedbackMessage::COMPLETED, 'body' => 'تقرير المشروع الكامل', 'completed_at' => now()]);

        return [$user, $course, $project, $submission];
    }
}
