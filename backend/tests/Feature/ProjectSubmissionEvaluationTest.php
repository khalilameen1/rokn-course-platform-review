<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\EvaluateProjectSubmission;
use App\Jobs\GenerateProjectFeedback;
use App\Models\AiEntitlementUsage;
use App\Models\AiUsageEvent;
use App\Models\Course;
use App\Models\CourseAccessPlan;
use App\Models\CourseEnrollment;
use App\Models\CourseModule;
use App\Models\CourseSection;
use App\Models\InternalSignal;
use App\Models\Lesson;
use App\Models\Order;
use App\Models\Project;
use App\Models\ProjectSubmission;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\AiConsentService;
use App\Services\AiEntitlementBudgetService;
use App\Services\AiUsageSettlementService;
use App\Services\CourseAccessPlanService;
use App\Services\PaidAiCallExecutionService;
use App\Services\ProjectSubmissionEvaluationScheduler;
use App\Services\ProjectSubmissionEvaluationService;
use App\Services\ProjectSubmissionFileRetentionService;
use App\Services\ProjectSubmissionOrchestrator;
use App\Services\ProjectSubmissionPresenter;
use App\Services\ProjectSubmissionReviewService;
use App\Services\ProjectSubmissionService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class ProjectSubmissionEvaluationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Tracked uploads commit the cleanup ledger before writing bytes.
        // Like AdminCourseImageReplacementTransactionTest, use no outer test transaction.
        $this->artisan('migrate:fresh')->assertExitCode(0);
        Bus::fake();
        Storage::fake('local');
        Http::preventStrayRequests();
        config(['projects.submission_disk' => 'local', 'openrouter.api_key' => 'test-key',
            'openrouter.endpoint' => 'https://openrouter.test/review', 'openrouter.default_model' => 'test/model',
            'openrouter.project_model' => 'test/model', 'openrouter.allowed_models' => ['test/model'],
            'openrouter.fallback_models' => []]);
    }

    public function test_nonblank_image_is_reviewed_against_the_assignment_and_unrelated_decision_does_not_pass(): void
    {
        $this->fakeDecision('needs_changes', 'الصورة مش محاولة للشعار المطلوب ارفع صورة الشعار اللي نفذته');
        [$submission] = $this->submit(image: true);
        self::assertSame('pending', $submission->review_status);
        $job = new EvaluateProjectSubmission($submission->id);
        app()->call([$job, 'handle']);
        $result = $submission->fresh();
        self::assertSame('needs_resubmission', $result->review_status);
        self::assertSame('relevance_review', $result->review_source);
        self::assertNull($result->score);
        self::assertFalse(data_get($result->submission_metadata, 'progression_credit'));
        self::assertStringContainsString('الشعار', $result->feedback);
        Http::assertSentCount(1);
        $request = Http::recorded()->first()[0];
        self::assertStringContainsString('صمم شعار شجرة', $request['messages'][1]['content'][0]['text']);
        self::assertStringStartsWith('data:image/png;base64,', $request['messages'][1]['content'][1]['image_url']['url']);
        self::assertArrayNotHasKey('tools', $request->data());
        $format = $request['response_format'];
        self::assertSame('json_schema', $format['type']);
        self::assertTrue($format['json_schema']['strict']);
        self::assertTrue($request['provider']['require_parameters']);
        $schema = $format['json_schema']['schema'];
        self::assertSame(['decision', 'reason'], $schema['required']);
        self::assertSame(['relevant_effort', 'needs_changes', 'unavailable'], $schema['properties']['decision']['enum']);
        self::assertSame('string', $schema['properties']['reason']['type']);
        self::assertFalse($schema['additionalProperties']);
        Bus::assertNotDispatched(GenerateProjectFeedback::class);
    }

    public function test_relevant_pass_only_attempt_is_platform_funded_and_never_consumes_report_quota(): void
    {
        $this->fakeDecision('relevant_effort', 'محاولتك مرتبطة بالمطلوب وتقدر تكمل');
        [$submission] = $this->submit(image: true);
        app()->call([new EvaluateProjectSubmission($submission->id), 'handle']);
        $result = $submission->fresh();
        self::assertSame('passed', $result->review_status);
        self::assertNull($result->score);
        self::assertFalse(data_get($result->submission_metadata, 'skill_verified'));
        self::assertTrue(data_get($result->submission_metadata, 'progression_credit'));
        self::assertSame(0, AiEntitlementUsage::query()->count());
        $event = AiUsageEvent::query()->sole();
        self::assertSame('project_review', $event->feature);
        self::assertSame('completed', $event->status);
        self::assertSame('platform', data_get($event->metadata, 'funding_source'));
        self::assertSame('0.010000', $event->cost_usd);
        self::assertNull($result->feedbackThread);
        Bus::assertNotDispatched(GenerateProjectFeedback::class);
        app()->call([new EvaluateProjectSubmission($submission->id), 'handle']);
        Http::assertSentCount(1);
    }

    public function test_inactive_owner_does_not_take_an_active_learners_recovery_slot(): void
    {
        [$first, $owner] = $this->submit();
        [$second] = $this->submit();
        $owner->forceFill(['active' => false])->save();
        // Both the original queue uniqueness lock and the evaluation deadline have elapsed.
        $this->travel(2)->minutes();
        Bus::fake();
        $scheduler = app(ProjectSubmissionEvaluationScheduler::class);
        self::assertSame(1, $scheduler->recoverDue(1));
        self::assertSame(0, $scheduler->recoverDue(1));
        self::assertTrue($second->fresh()->auto_pass_at->isFuture());
        self::assertTrue($first->fresh()->auto_pass_at->isPast());
        Bus::assertDispatched(EvaluateProjectSubmission::class, 1);
    }

    public function test_recovery_deadline_never_auto_accepts_an_unreviewed_submission(): void
    {
        [$submission] = $this->submit();
        $submission->forceFill(['auto_pass_at' => now()->subSecond()])->save();
        $result = app(ProjectSubmissionEvaluationScheduler::class)->dispatchIfDue($submission);
        self::assertSame('pending', $result->review_status);
        self::assertNull($result->review_source);
        self::assertNull($result->score);
        self::assertSame('queued', data_get($result->submission_metadata, 'evaluation.status'));
        Http::assertNothingSent();
    }

    public function test_a_learner_can_request_staff_review_of_an_unavailable_attempt_once(): void
    {
        [$submission, $user] = $this->submit(image: true);
        $endpoint = "/api/v1/project-submissions/{$submission->public_id}/review/request-human";
        $this->actingAs($user, 'api')->postJson($endpoint)->assertStatus(409);

        Storage::disk('local')->delete($submission->submission_file);
        app()->call([new EvaluateProjectSubmission($submission->id), 'handle']);
        $evaluations = app(ProjectSubmissionEvaluationService::class);
        self::assertTrue($evaluations->canRetry($submission->fresh()));

        $reviewer = User::query()->forceCreate([
            'name' => 'Project reviewer', 'email' => 'reviewer@example.test',
            'password' => bcrypt('fixture'), 'active' => true, 'role' => 'admin',
        ]);
        $this->actingAs($reviewer, 'api')->postJson($endpoint)->assertNotFound();
        $this->actingAs($user, 'api')->postJson($endpoint)->assertStatus(202)
            ->assertJsonPath('data.human_review_requested', true)
            ->assertJsonPath('data.human_review_endpoint', null)
            ->assertJsonPath('data.can_retry_review', false);
        $requestedAt = data_get($submission->fresh()->submission_metadata, 'human_review_requested_at');
        self::assertNotEmpty($requestedAt);
        $this->travel(5)->seconds();
        $this->postJson($endpoint)->assertStatus(202)->assertJsonPath('data.human_review_requested', true);
        self::assertSame($requestedAt, data_get($submission->fresh()->submission_metadata, 'human_review_requested_at'));
        self::assertSame(0, AiUsageEvent::query()->count());

        $reviewed = app(ProjectSubmissionReviewService::class)
            ->reviewByStaff($submission->fresh(), $reviewer, true, 'تمت المراجعة');
        self::assertSame('admin_manual', $reviewed->review_source);
        self::assertSame('passed', $reviewed->review_status);
        $this->getJson("/api/v1/project-submissions/{$submission->public_id}")->assertOk()
            ->assertJsonPath('data.human_review_requested', false)
            ->assertJsonPath('data.can_continue', true);
        Http::assertNothingSent();
    }

    public static function unusableResponses(): array
    {
        $decision = '{"decision":"relevant_effort","reason":"محاولة مناسبة"}';

        return ['malformed' => ['not a decision'],
            'missing reason' => ['{"decision":"relevant_effort"}'],
            'non-text reason' => ['{"decision":"relevant_effort","reason":42}'],
            'prefixed prose' => ["النتيجة\n```json\n{$decision}\n```"],
            'suffixed prose' => ["```json\n{$decision}\n```\nتقدر تكمل"],
            'multiple blocks' => ["```json\n{$decision}\n```\n```json\n{$decision}\n```"],
            'unclosed block' => ["```json\n{$decision}"],
            'non-json block' => ["```text\n{$decision}\n```"],
            'truncated object' => ["```json\n{\"decision\":\"relevant_effort\"\n```"],
            'fenced unavailable' => ["```json\n{\"decision\":\"unavailable\",\"reason\":\"الصورة غير واضحة\"}\n```"],
            'unreadable by model' => [json_encode([
                'decision' => 'unavailable', 'reason' => 'مش قادر أشوف الملف بوضوح',
            ])]];
    }

    public static function appealDecisions(): array
    {
        return ['accepted' => [true, 'passed'], 'changes upheld' => [false, 'needs_changes']];
    }

    #[DataProvider('appealDecisions')]
    public function test_a_staff_review_can_resolve_an_appeal_on_the_original_ai_rejection(bool $passed, string $status): void
    {
        $this->fakeDecision('needs_changes', 'ضيف ما يوضح تنفيذ الشعار');
        [$submission, $user] = $this->submit(image: true);
        app()->call([new EvaluateProjectSubmission($submission->id), 'handle']);
        $submission->refresh();
        $file = $submission->submission_file;
        self::assertNotEmpty($file);
        Storage::disk('local')->assertExists($file);

        $uri = "/api/v1/project-submissions/{$submission->public_id}";
        $endpoint = $uri.'/review/request-human';
        $this->actingAs($user, 'api')->getJson($uri)->assertOk()
            ->assertJsonPath('data.human_review_endpoint', $endpoint);
        $this->postJson($endpoint)->assertStatus(202)
            ->assertJsonPath('data.human_review_requested', true)
            ->assertJsonPath('data.can_submit', false);

        $reviews = app(ProjectSubmissionReviewService::class);
        $oldAiRequest = (string) data_get($submission->submission_metadata, 'evaluation.request_id');
        $reviews->applyEvaluationOutcome($submission->fresh(), $oldAiRequest, true, 'رد آلي متأخر');
        self::assertTrue($submission->fresh()->awaitsHumanReview());
        $this->travel(31)->days();
        self::assertSame(0, app(ProjectSubmissionFileRetentionService::class)->purgeExpiredTerminalFailures(10));
        Storage::disk('local')->assertExists($file);

        $reviewer = User::query()->forceCreate([
            'name' => 'Reviewer', 'email' => 'appeals@example.test',
            'password' => bcrypt('fixture'), 'active' => true, 'role' => 'admin',
        ]);
        $reviews->reviewByStaff($submission->fresh(), $reviewer, $passed, 'نتيجة فريق ركن');
        $this->getJson($uri)->assertOk()
            ->assertJsonPath('data.submission_status', $status)
            ->assertJsonPath('data.human_review_requested', false)
            ->assertJsonPath('data.human_review_endpoint', null)
            ->assertJsonPath('data.feedback', 'نتيجة فريق ركن');
        self::assertSame('admin_manual', $submission->fresh()->review_source);
        $notices = InternalSignal::query()->where('type', 'project.review.notification')->orderBy('id')->get();
        self::assertCount(2, $notices);
        self::assertTrue(data_get($notices->last()->payload, 'human_review'));
        Http::assertSentCount(1);
    }

    public static function completeDecisionBlocks(): array
    {
        return [
            'json rejection' => ['json', "\n", 'needs_changes', 'needs_resubmission'],
            'plain acceptance' => ['', "\n", 'relevant_effort', 'passed'],
            'json windows lines' => ['json', "\r\n", 'relevant_effort', 'passed'],
        ];
    }

    #[DataProvider('completeDecisionBlocks')]
    public function test_complete_json_code_block_preserves_the_actual_review_decision(
        string $language, string $newline, string $decision, string $status
    ): void {
        $reason = 'ارفع صورتين لنفس المشروع فيهم بداية ونهاية واضحة للحركة';
        $message = "```{$language}{$newline}".json_encode(compact('decision', 'reason'))."{$newline}```";
        Http::fake(['*' => Http::response($this->providerResult($message))]);
        [$submission] = $this->submit();
        app()->call([new EvaluateProjectSubmission($submission->id), 'handle']);
        self::assertSame($status, $submission->fresh()->review_status);
        self::assertSame($reason, $submission->fresh()->feedback);
        self::assertSame('ready', data_get($submission->fresh()->submission_metadata, 'evaluation.status'));
        self::assertSame('completed', AiUsageEvent::query()->sole()->status);
        Http::assertSentCount(1);
    }

    public function test_previously_unavailable_fenced_paid_response_is_restored_without_another_generation_or_charge(): void
    {
        [$submission, $user, $enrollment] = $this->submit();
        $budget = app(AiEntitlementBudgetService::class);
        $calls = app(PaidAiCallExecutionService::class);
        $requestId = data_get($submission->submission_metadata, 'evaluation.request_id');
        $event = $budget->reserveProjectReview($enrollment, 1000, 'test/model', $requestId);
        $execution = (string) Str::uuid();
        $calls->beginForActiveUser($event, $execution, $user->id);
        $reason = 'الصورتين مش بيوضحوا نفس الأوبچكت في وضعين مختلفين على نفس الخط الزمني، لازم ترفع صورتين لنفس المشروع فيهم بداية ونهاية واضحة للحركة.';
        $result = ['message' => "```json\n".json_encode(['decision' => 'needs_changes', 'reason' => $reason])."\n```",
            'usage' => ['prompt_tokens' => 2082, 'completion_tokens' => 111, 'total_tokens' => 2193, 'cost' => .005274],
            'entitlement_delivered' => false];
        $calls->landSuccessfulResultForActiveUser($event, $execution, $user->id, $result);
        app(AiUsageSettlementService::class)->settle($event, $result);
        $metadata = $submission->submission_metadata;
        $metadata['evaluation'] = array_merge($metadata['evaluation'], [
            'status' => 'unavailable', 'reason' => 'review_result_unavailable', 'retry_safe' => false,
            'failed_at' => now()->toIso8601String(), 'worker_execution_id' => $execution,
        ]);
        $submission->forceFill(['submission_metadata' => $metadata, 'auto_pass_at' => null])->save();
        $evaluations = app(ProjectSubmissionEvaluationService::class);
        self::assertTrue($evaluations->canRetry($submission->fresh()));
        $retry = $evaluations->retryEvaluation($submission->fresh(), $user);
        app()->call([new EvaluateProjectSubmission($retry->id), 'handle']);
        self::assertSame('needs_resubmission', $submission->fresh()->review_status);
        self::assertSame($reason, $submission->fresh()->feedback);
        self::assertSame($requestId, AiUsageEvent::query()->sole()->request_id);
        self::assertSame('0.005274', $event->fresh()->cost_usd);
        self::assertSame(1, (int) data_get($event->fresh()->metadata, 'provider_call_attempt'));
        self::assertSame(1, ProjectSubmission::query()->count());
        Http::assertNothingSent();
    }

    #[DataProvider('unusableResponses')]
    public function test_unusable_provider_answer_is_not_a_student_rejection_or_a_fake_retry(string $message): void
    {
        Http::fake(['*' => Http::response($this->providerResult($message))]);
        [$submission] = $this->submit();
        app()->call([new EvaluateProjectSubmission($submission->id), 'handle']);
        $result = $submission->fresh();
        self::assertSame('pending', $result->review_status);
        self::assertSame('unavailable', data_get($result->submission_metadata, 'evaluation.status'));
        self::assertFalse(app(ProjectSubmissionEvaluationService::class)->canRetry($result));
        self::assertNull($result->reviewed_at);
        self::assertSame('completed', AiUsageEvent::query()->sole()->status);
    }

    public function test_unknown_provider_timeout_stops_review_without_repeating_a_paid_call(): void
    {
        Http::fake(['*' => Http::failedConnection()]);
        [$submission] = $this->submit();
        $job = new EvaluateProjectSubmission($submission->id);
        app()->call([$job, 'handle']);
        $result = $submission->fresh();
        self::assertSame('pending', $result->review_status);
        self::assertSame('provider_outcome_unknown', data_get($result->submission_metadata, 'evaluation.reason'));
        self::assertFalse(app(ProjectSubmissionEvaluationService::class)->canRetry($result));
        self::assertSame('completed', AiUsageEvent::query()->sole()->status);
        self::assertSame('0.050000', AiUsageEvent::query()->sole()->cost_usd);
        app()->call([$job, 'handle']);
        self::assertSame(1, (int) data_get(AiUsageEvent::query()->sole()->metadata, 'provider_call_attempt'));
        self::assertSame(0, AiEntitlementUsage::query()->count());
    }

    public static function storedOutcomes(): array
    {
        return ['landed' => [false], 'settled before presentation' => [true]];
    }

    #[DataProvider('storedOutcomes')]
    public function test_known_paid_result_is_restored_without_another_provider_call(bool $settled): void
    {
        [$submission, , $enrollment] = $this->submit();
        $budget = app(AiEntitlementBudgetService::class);
        $calls = app(PaidAiCallExecutionService::class);
        $event = $budget->reserveProjectReview($enrollment, 1000, 'test/model',
            data_get($submission->submission_metadata, 'evaluation.request_id'));
        $execution = (string) Str::uuid();
        $calls->beginForActiveUser($event, $execution, $submission->user_id);
        $result = ['message' => json_encode(['decision' => 'relevant_effort', 'reason' => 'محاولة مناسبة']),
            'usage' => ['total_tokens' => 50, 'cost' => .01], 'provider_request_id' => 'landed-review'];
        $calls->landSuccessfulResultForActiveUser($event, $execution, $submission->user_id, $result);
        if ($settled) {
            app(AiUsageSettlementService::class)->settle($event, $result);
        }
        app()->call([new EvaluateProjectSubmission($submission->id), 'handle']);
        self::assertSame('passed', $submission->fresh()->review_status);
        self::assertSame('completed', $event->fresh()->status);
        self::assertSame(1, (int) data_get($event->fresh()->metadata, 'provider_call_attempt'));
        Http::assertNothingSent();
    }

    public function test_provider_known_rejection_can_be_retried_on_the_same_request_without_another_submission(): void
    {
        Http::fake(['*' => Http::sequence()->push(['error' => ['message' => 'busy']], 429)
            ->push($this->providerResult(json_encode(['decision' => 'relevant_effort', 'reason' => 'محاولة مناسبة'])))]);
        [$submission, $user] = $this->submit();
        app()->call([new EvaluateProjectSubmission($submission->id), 'handle']);
        $evaluations = app(ProjectSubmissionEvaluationService::class);
        self::assertTrue($evaluations->canRetry($submission->fresh()));
        $requestId = data_get($submission->submission_metadata, 'evaluation.request_id');
        $retry = $evaluations->retryEvaluation($submission->fresh(), $user);
        app()->call([new EvaluateProjectSubmission($retry->id), 'handle']);
        self::assertSame('passed', $retry->fresh()->review_status);
        self::assertSame($requestId, AiUsageEvent::query()->sole()->request_id);
        self::assertSame(1, ProjectSubmission::query()->count());
        self::assertSame(2, (int) data_get(AiUsageEvent::query()->sole()->metadata, 'provider_call_attempt'));
    }

    public function test_an_old_review_retry_keeps_its_reservation_while_waiting_for_the_worker(): void
    {
        config(['openrouter.queue_stale_seconds' => 1500, 'course_plans.ai_reservation_ttl_seconds' => 1200]);
        Http::fake(['*' => Http::sequence()->push(['error' => ['message' => 'busy']], 429)
            ->push($this->providerResult(json_encode(['decision' => 'relevant_effort', 'reason' => 'محاولة مناسبة'])))]);
        [$submission, $user] = $this->submit();
        app()->call([new EvaluateProjectSubmission($submission->id), 'handle']);
        $event = AiUsageEvent::query()->sole();
        self::assertSame('failed', $event->status);

        $this->travel(1)->hours();
        $retry = app(ProjectSubmissionEvaluationService::class)->retryEvaluation($submission->fresh(), $user);
        $this->travel(3)->minutes();
        app(AiEntitlementBudgetService::class)->releaseExpiredReservations();
        self::assertSame('reserved', $event->fresh()->status);

        app()->call([new EvaluateProjectSubmission($retry->id), 'handle']);
        self::assertSame('passed', $retry->fresh()->review_status);
        self::assertSame('completed', $event->fresh()->status);
        self::assertSame(1, AiUsageEvent::query()->count());
        self::assertSame(2, (int) data_get($event->fresh()->metadata, 'provider_call_attempt'));
        Http::assertSentCount(2);
    }

    public function test_full_admitted_learner_text_reaches_the_reviewer_including_the_end(): void
    {
        $this->fakeDecision('relevant_effort', 'محاولة مناسبة');
        $text = str_repeat('تفاصيل التنفيذ ', 700).'<svg>نهاية الدليل</svg>';
        [$submission] = $this->submit(text: $text);
        app()->call([new EvaluateProjectSubmission($submission->id), 'handle']);
        Http::assertSentCount(1);
        self::assertStringContainsString($text, Http::recorded()->first()[0]['messages'][1]['content'][0]['text']);
    }

    public function test_daily_limit_does_not_spend_a_retry_or_offer_one_before_the_day_resets(): void
    {
        $this->travelTo(Carbon::parse('2026-12-10 21:59:30 UTC'));
        config(['projects.evaluation_daily_attempt_limit' => 1]);
        [$submission, $user, $enrollment] = $this->submit();
        app(AiEntitlementBudgetService::class)->reserveProjectReview($enrollment, 1000, 'test/model', (string) Str::uuid());
        app()->call([new EvaluateProjectSubmission($submission->id), 'handle']);
        $evaluations = app(ProjectSubmissionEvaluationService::class);
        self::assertSame('review_daily_limit', data_get($submission->fresh()->submission_metadata, 'evaluation.reason'));
        self::assertFalse($evaluations->canRetry($submission->fresh()));
        $this->travel(1)->minute();
        self::assertTrue($evaluations->canRetry($submission->fresh()));
        $retry = $evaluations->retryEvaluation($submission->fresh(), $user);
        self::assertSame(0, data_get($retry->submission_metadata, 'evaluation.retry_count'));
        Http::assertNothingSent();
    }

    public function test_worker_death_settles_unknown_and_old_worker_cannot_fail_a_new_claim(): void
    {
        [$submission, , $enrollment] = $this->submit();
        $job = new EvaluateProjectSubmission($submission->id);
        $event = app(AiEntitlementBudgetService::class)->reserveProjectReview($enrollment, 1000, 'test/model',
            data_get($submission->submission_metadata, 'evaluation.request_id'));
        app(PaidAiCallExecutionService::class)->beginForActiveUser($event, $job->executionId, $submission->user_id);
        $metadata = $submission->submission_metadata;
        $metadata['evaluation']['status'] = 'processing';
        $metadata['evaluation']['worker_execution_id'] = $job->executionId;
        $submission->forceFill(['submission_metadata' => $metadata])->save();
        app(ProjectSubmissionEvaluationService::class)->fail($submission->id, 'old-worker');
        self::assertSame('reserved', $event->fresh()->status);
        $job->failed(new \RuntimeException('worker timeout'));
        self::assertSame('completed', $event->fresh()->status);
        self::assertSame('pending', $submission->fresh()->review_status);
        self::assertFalse(app(ProjectSubmissionEvaluationService::class)->canRetry($submission->fresh()));
        Http::assertNothingSent();
    }

    public function test_accepted_submission_is_not_evaluated_again(): void
    {
        [$submission] = $this->submit();
        $submission->forceFill(['review_status' => 'passed', 'review_source' => 'relevance_review',
            'feedback' => 'قبول سابق', 'reviewed_at' => now(), 'auto_pass_at' => now()->subDay()])->save();
        $result = app(ProjectSubmissionEvaluationScheduler::class)->dispatchIfDue($submission);
        app()->call([new EvaluateProjectSubmission($submission->id), 'handle']);
        self::assertSame('passed', $result->review_status);
        self::assertSame('relevance_review', $result->review_source);
        self::assertSame('قبول سابق', $submission->fresh()->feedback);
        self::assertSame(0, AiUsageEvent::query()->count());
        Http::assertNothingSent();
    }

    public function test_paid_report_is_queued_only_after_a_relevant_decision(): void
    {
        $this->fakeDecision('relevant_effort', 'محاولة مناسبة');
        [$submission] = $this->submit(report: true);
        Bus::assertNotDispatched(GenerateProjectFeedback::class);
        app()->call([new EvaluateProjectSubmission($submission->id), 'handle']);
        self::assertSame('passed', $submission->fresh()->review_status);
        self::assertSame('queued', data_get($submission->fresh()->submission_metadata, 'ai_feedback.status'));
        Bus::assertDispatched(GenerateProjectFeedback::class);
        self::assertSame('project_review', AiUsageEvent::query()->sole()->feature);
        self::assertSame(0, AiEntitlementUsage::query()->count());
        Http::assertSentCount(1);
    }

    #[DataProvider('projectReportDeliveryOrders')]
    public function test_project_return_and_resubmission_keep_one_attempt_as_the_report_arrives(array $delivery): void
    {
        [$user, $course, $project] = $this->submissionContext(report: true);
        $module = CourseModule::query()->create(['course_id' => $course->id, 'title_ar' => 'الوحدة التالية', 'order' => 2]);
        $mediaId = (string) Str::uuid();
        $lesson = Lesson::factory()->create([
            'list_id' => $course->id, 'is_opened' => false, 'bunny_video_id' => $mediaId,
            'video_source_type' => 'bunny',
        ]);
        $lesson->mediaState()->create([
            'provider' => 'bunny', 'provider_media_id' => $mediaId,
            'status' => 'ready', 'duration_seconds' => 60, 'last_reconciled_at' => now(),
        ]);
        CourseSection::factory()->lesson()->create([
            'course_id' => $course->id, 'module_id' => $module->id,
            'sectionable_type' => Lesson::class, 'sectionable_id' => $lesson->id,
        ]);
        $report = 'جرّب تبسيط الأشكال المستخدمة في الشعار';
        Http::fake(['*' => Http::sequence()
            ->push($this->providerResult('{"decision":"relevant_effort","reason":"محاولة مناسبة"}'))
            ->push([...$this->providerResult($report), 'id' => 'generation-report'])]);
        $this->actingAs($user, 'api')->withHeader('Accept-Language', 'ar');

        $attempt = (string) Str::uuid();
        $endpoint = "/api/v1/projects/{$project->id}/submissions";
        $send = fn () => $this->postJson($endpoint, [
            'client_submission_id' => $attempt,
            'submission_text' => 'استخدمت مثلثين لتكوين الشجرة ومستطيل للجذع وجربت تقليل عدد الألوان',
        ])->assertStatus(202);
        $submissionId = $send()->assertJsonPath('data.can_continue', false)->json('data.id');
        $map = "/api/v1/courses/{$course->id}/details";
        $status = '/api/v1/project-submissions/'.$submissionId;
        $this->getJson($map)->assertOk()->assertJsonPath('data.modules.1.sections.0.is_locked', true)
            ->assertJsonPath('data.modules.1.sections.0.lock_reason', 'module_project_not_passed');
        $this->getJson($endpoint.'/lookup?client_submission_id='.$attempt)->assertOk()
            ->assertJsonPath('data.id', $submissionId)->assertJsonPath('data.submission_status', 'evaluating');

        $review = Bus::dispatched(EvaluateProjectSubmission::class)->sole();
        app()->call([$review, 'handle']);
        $this->getJson($status)->assertOk()->assertJsonPath('data.can_continue', true)
            ->assertJsonPath('data.report_status', 'queued');
        $reportWorker = Bus::dispatched(GenerateProjectFeedback::class)->sole();
        $expectedReport = 'queued';
        foreach ($delivery as $event) {
            if ($event === 'report') {
                app()->call([$reportWorker, 'handle']);
                $expectedReport = 'ready';
            } elseif ($event === 'retry') {
                $send()->assertJsonPath('data.id', $submissionId)
                    ->assertJsonPath('data.can_continue', true)->assertJsonPath('data.report_status', $expectedReport);
            } else {
                $this->getJson($status)->assertOk()->assertJsonPath('data.id', $submissionId)
                    ->assertJsonPath('data.report_status', $expectedReport);
                $this->getJson($map)->assertOk()->assertJsonPath('data.modules.1.sections.0.is_locked', false)
                    ->assertJsonPath('data.modules.0.sections.0.content.latest_submission.id', $submissionId)
                    ->assertJsonPath('data.modules.0.sections.0.content.latest_submission.report_status', $expectedReport);
            }
        }

        app()->call([$reportWorker, 'handle']);
        $this->getJson($status)->assertOk()->assertJsonPath('data.report_status', 'ready')
            ->assertJsonCount(1, 'data.feedback_thread.messages')
            ->assertJsonPath('data.feedback_thread.messages.0.text', $report);
        self::assertSame($submissionId, ProjectSubmission::query()->sole()->public_id);
        Bus::assertDispatchedTimes(EvaluateProjectSubmission::class, 1);
        Bus::assertDispatchedTimes(GenerateProjectFeedback::class, 1);
        Http::assertSentCount(2);
    }

    /** @return iterable<string, array{list<string>}> */
    public static function projectReportDeliveryOrders(): iterable
    {
        $events = ['reopen', 'retry', 'report'];
        foreach ($events as $first) {
            foreach (array_diff($events, [$first]) as $second) {
                $last = array_values(array_diff($events, [$first, $second]))[0];

                yield "$first, $second, $last" => [[$first, $second, $last]];
            }
        }
    }

    public function test_exhausted_report_quota_does_not_block_submission_or_platform_funded_review(): void
    {
        [$previous, $user, $enrollment] = $this->submit(report: true);
        $previous->forceFill(['review_status' => ProjectSubmission::STATUS_NEEDS_RESUBMISSION])->save();
        $project = $previous->project;
        $project->forceFill(['submission_text_enabled' => true])->save();
        $usage = AiEntitlementUsage::query()->create([
            'enrollment_id' => $enrollment->id, 'access_plan_id' => $enrollment->access_plan_id,
            'feature' => AiEntitlementUsage::FEATURE_PROJECT_FEEDBACK,
            'used_tokens' => 4000, 'reserved_tokens' => 0, 'used_requests' => 1,
            'used_cost_usd' => '.100000', 'reserved_cost_usd' => '0',
        ]);
        $result = app(ProjectSubmissionOrchestrator::class)->submit($user, $project,
            'محاولة جديدة لتنفيذ الشعار باستخدام الأشكال', [], (string) Str::uuid(), []);
        self::assertSame('submitted', $result['state']);
        $submission = $result['submission'];
        self::assertSame('pending', $submission->review_status);
        $this->fakeDecision('relevant_effort', 'محاولة مناسبة');
        app()->call([new EvaluateProjectSubmission($submission->id), 'handle']);
        self::assertSame('passed', $submission->fresh()->review_status);
        Bus::assertDispatched(GenerateProjectFeedback::class);
        app()->call([new GenerateProjectFeedback($submission->id), 'handle']);
        $submission->refresh();
        self::assertSame('passed', $submission->review_status);
        self::assertSame('plan_budget_reached', data_get($submission->submission_metadata, 'ai_feedback.reason'));
        $payload = app(ProjectSubmissionPresenter::class)->present($submission);
        self::assertTrue($payload['can_continue']);
        self::assertSame('failed', $payload['report_status']);
        self::assertNull($submission->feedbackThread);
        self::assertSame(4000, $usage->fresh()->used_tokens);
        self::assertSame(0, $usage->fresh()->reserved_tokens);
        self::assertSame('0.100000', $usage->fresh()->used_cost_usd);
        self::assertSame('project_review', AiUsageEvent::query()->sole()->feature);
        Http::assertSentCount(1);
    }

    public function test_missing_shared_storage_image_is_unavailable_without_a_paid_call_or_student_rejection(): void
    {
        config(['filesystems.disks.shared-review' => ['driver' => 'local', 'root' => storage_path('framework/testing/shared-review')]]);
        Storage::fake('shared-review');
        config(['projects.submission_disk' => 'shared-review']);
        [$submission] = $this->submit(image: true);
        Storage::disk('shared-review')->delete($submission->submission_file);
        app()->call([new EvaluateProjectSubmission($submission->id), 'handle']);
        self::assertSame('pending', $submission->fresh()->review_status);
        self::assertSame('review_input_unavailable', data_get($submission->fresh()->submission_metadata, 'evaluation.reason'));
        self::assertTrue(app(ProjectSubmissionEvaluationService::class)->canRetry($submission->fresh()));
        self::assertSame(0, AiUsageEvent::query()->count());
        Http::assertNothingSent();
    }

    public static function completeTextFormats(): array
    {
        return ['text' => [false], 'Word' => [true]];
    }

    public function test_arabic_text_upload_is_accepted_when_the_effort_sample_ends_inside_a_character(): void
    {
        $content = str_repeat('نفذت المشروع على ثلاث مراحل وحددت النتيجة ومن ثم راجعت العمل وكتبت أسباب اختياراتي. ', 550);
        $upload = UploadedFile::fake()->createWithContent('project-notes.txt', $content);

        [$submission] = $this->submit(file: $upload);

        self::assertSame(ProjectSubmission::EFFORT_VALID, $submission->effort_status);
        self::assertSame(ProjectSubmission::STATUS_PENDING, $submission->review_status);
        self::assertSame($content, Storage::disk('local')->get($submission->submission_file));
        Bus::assertDispatched(EvaluateProjectSubmission::class);
    }

    public static function projectReviewStages(): array
    {
        return [
            'participation review' => [false],
            'coach report' => [true],
        ];
    }

    #[DataProvider('projectReviewStages')]
    public function test_a_missing_attachment_registration_never_grades_only_the_remaining_files(bool $report): void
    {
        $file = UploadedFile::fake()->createWithContent('steps.txt', 'خطوات رسم الشعار باستخدام الأشكال');
        [$submission] = $this->submit(image: true, report: $report, file: $file);
        if ($report) {
            $this->fakeDecision('relevant_effort', 'محاولة مناسبة');
            app()->call([new EvaluateProjectSubmission($submission->id), 'handle']);
            self::assertSame('passed', $submission->fresh()->review_status);
        }

        $missing = $submission->aiInputAttachments()->where('original_file_name', 'attempt.png')->sole();
        $missing->delete();
        Storage::disk($missing->storage_disk)->assertExists($missing->storage_path);
        self::assertSame(1, $submission->aiInputAttachments()->count());

        if ($report) {
            app()->call([new GenerateProjectFeedback($submission->id), 'handle']);
            $result = $submission->fresh();
            self::assertSame('passed', $result->review_status);
            self::assertSame('attachment_unavailable', data_get($result->submission_metadata, 'ai_feedback.reason'));
            self::assertSame('project_review', AiUsageEvent::query()->sole()->feature);
            Http::assertSentCount(1);
        } else {
            app()->call([new EvaluateProjectSubmission($submission->id), 'handle']);
            $result = $submission->fresh();
            self::assertSame('pending', $result->review_status);
            self::assertSame('review_input_unavailable', data_get($result->submission_metadata, 'evaluation.reason'));
            self::assertTrue(app(ProjectSubmissionEvaluationService::class)->canRetry($result));
            self::assertSame(0, AiUsageEvent::query()->count());
            Http::assertNothingSent();
        }
    }

    #[DataProvider('completeTextFormats')]
    public function test_reviewer_receives_the_end_of_text_files_beyond_the_report_excerpt_limit(bool $word): void
    {
        $this->fakeDecision('relevant_effort', 'محاولة مناسبة');
        $text = str_repeat('خطوات تنفيذ الشعار باستخدام الأشكال ', 1000).'FINAL RELEVANT EVIDENCE <svg>tree</svg>';
        $file = $word ? $this->wordFile($text) : UploadedFile::fake()->createWithContent('work.txt', $text);
        [$submission] = $this->submit(file: $file);
        app()->call([new EvaluateProjectSubmission($submission->id), 'handle']);
        self::assertSame('passed', $submission->fresh()->review_status);
        Http::assertSentCount(1);
        $request = Http::recorded()->first()[0];
        self::assertStringContainsString($text, $request['messages'][1]['content'][1]['text']);
        self::assertGreaterThan(15000, AiUsageEvent::query()->sole()->reserved_tokens);
    }

    private function fakeDecision(string $decision, string $reason): void
    {
        Http::fake(['*' => Http::response($this->providerResult(json_encode(compact('decision', 'reason'))))]);
    }

    private function providerResult(string $message): array
    {
        return ['id' => 'generation-review', 'choices' => [['message' => ['content' => $message]]],
            'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 30, 'total_tokens' => 130, 'cost' => .01]];
    }

    /** @return array{User, Course, Project, CourseEnrollment} */
    private function submissionContext(bool $report): array
    {
        $user = new User;
        $user->forceFill(['name' => 'Review learner', 'email' => Str::uuid().'@test.rokn',
            'password' => bcrypt('test'), 'active' => true, 'role' => 'client'])->save();
        app(AiConsentService::class)->record($user, true);
        $course = Course::factory()->make();
        $course->forceFill(['tenant_id' => 1, 'is_coming_soon' => false])->save();
        $project = Project::factory()->create(['requirements_text_ar' => 'صمم شعار شجرة باستخدام الأشكال',
            'requirements_text_en' => 'صمم شعار شجرة باستخدام الأشكال']);
        $module = CourseModule::query()->create(['course_id' => $course->id, 'title_ar' => 'الوحدة', 'order' => 1]);
        CourseSection::factory()->project()->create(['course_id' => $course->id, 'module_id' => $module->id,
            'sectionable_type' => Project::class, 'sectionable_id' => $project->id]);
        $plan = CourseAccessPlan::query()->create(['course_id' => $course->id, 'code' => $report ? 'guided' : 'basic',
            'name_ar' => 'تعلم', 'price_coins' => 100, 'minimum_paid_coins' => $report ? 100 : 0,
            'project_feedback_level' => $report ? 'report' : 'pass_only',
            'project_feedback_token_budget' => $report ? 4000 : 0,
            'project_feedback_budget_usd' => $report ? '.200000' : '0',
            'project_feedback_reserve_usd' => $report ? '.020000' : '0']);
        $terms = app(CourseAccessPlanService::class)->snapshot($plan->fresh());
        $order = null;
        if ($report) {
            $order = Order::query()->create(['user_id' => $user->id, 'course_id' => $course->id,
                'access_plan_id' => $plan->id, 'access_plan_snapshot' => $terms,
                'payment_method' => Order::PAYMENT_METHOD_WALLET_COINS, 'amount' => 100,
                'final_amount' => 100, 'total_coins' => 100, 'paid_coins' => 100, 'reward_coins' => 0,
                'status' => Order::STATUS_APPROVED, 'financial_status' => Order::FINANCIAL_SETTLED, 'approved_at' => now()]);
            $transaction = WalletTransaction::query()->create(['public_id' => (string) Str::uuid(),
                'user_id' => $user->id, 'direction' => 'debit', 'category' => 'course_purchase', 'bucket' => 'paid',
                'amount' => 100, 'paid_amount' => 100, 'reward_amount' => 0, 'balance_after' => 0,
                'paid_balance_after' => 0, 'reward_balance_after' => 0, 'source_type' => Course::class,
                'source_id' => $course->id, 'idempotency_key' => 'review-test:'.$order->id,
                'metadata' => ['order_id' => $order->id], 'occurred_at' => now()]);
            $order->forceFill(['wallet_transaction_id' => $transaction->id])->save();
        }
        $enrollment = new CourseEnrollment;
        $enrollment->forceFill(['tenant_id' => 1, 'user_id' => $user->id, 'course_id' => $course->id,
            'order_id' => $order?->id, 'access_plan_id' => $plan->id, 'access_plan_snapshot' => $terms,
            'is_active' => true, 'enrolled_at' => now()])->save();

        return [$user, $course, $project, $enrollment];
    }

    private function submit(bool $image = false, ?string $text = null, bool $report = false, ?UploadedFile $file = null): array
    {
        [$user, , $project, $enrollment] = $this->submissionContext($report);
        $files = $file ? [$file] : [];
        if ($image) {
            $canvas = imagecreatetruecolor(180, 180);
            imagefilledrectangle($canvas, 0, 0, 89, 179, imagecolorallocate($canvas, 240, 100, 20));
            imagefilledrectangle($canvas, 90, 0, 179, 179, imagecolorallocate($canvas, 20, 100, 240));
            ob_start();
            imagepng($canvas);
            $bytes = ob_get_clean();
            imagedestroy($canvas);
            $files[] = UploadedFile::fake()->createWithContent('attempt.png', $bytes);
        }
        $submission = app(ProjectSubmissionService::class)->submit($user, $project,
            ($image || $file) ? null : ($text ?? 'محاولة توضح خطوات تنفيذ الشعار باستخدام الأشكال'), $files, (string) Str::uuid());

        return [$submission, $user, $enrollment];
    }

    private function wordFile(string $text): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'review-test-');
        $zip = new \ZipArchive;
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>');
        $zip->addFromString('_rels/.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>');
        $zip->addFromString('word/document.xml', '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>'
            .htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8').'</w:t></w:r></w:p></w:body></w:document>');
        $zip->setCompressionName('word/document.xml', \ZipArchive::CM_STORE);
        $zip->close();
        try {
            return UploadedFile::fake()->createWithContent('work.docx', file_get_contents($path));
        } finally {
            unlink($path);
        }
    }
}
