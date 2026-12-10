<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\DeleteAccountFile;
use App\Models\AccountFileDeletion;
use App\Models\AiInputAttachment;
use App\Models\Course;
use App\Models\CourseAccessPlan;
use App\Models\CourseEnrollment;
use App\Models\CourseModule;
use App\Models\CourseSection;
use App\Models\Order;
use App\Models\Project;
use App\Models\ProjectSubmission;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\CourseAccessPlanService;
use App\Services\ProjectSubmissionFileRetentionService;
use App\Services\StoredFileReferenceService;
use App\Support\ProjectSubmissionEvaluationSnapshot;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class ProjectSubmissionFileRetentionContractTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Storage::fake('local');
        Storage::fake('public');
    }

    public function test_retention_detaches_every_database_reference_before_deleting_bytes(): void
    {
        $submission = $this->submission(ProjectSubmission::STATUS_NEEDS_RESUBMISSION, null);
        $files = [
            ['disk' => 'local', 'path' => 'projects/work.pdf'],
            ['disk' => 'public', 'path' => 'projects/extra.jpg'],
            ['disk' => 'local', 'path' => 'ai-inputs/work.png'],
        ];
        foreach ($files as $file) {
            Storage::disk($file['disk'])->put($file['path'], 'learner bytes');
        }
        $submission->forceFill([
            'submission_file' => 'projects/work.pdf',
            'original_file_name' => 'work.pdf',
            'mime_type' => 'application/pdf',
            'file_size' => 13,
            'submission_metadata' => [
                'storage_disk' => 'local',
                'files' => [
                    ['path' => 'projects/work.pdf', 'storage_disk' => 'local'],
                    ['path' => 'projects/extra.jpg', 'storage_disk' => 'public'],
                ],
                'request_fingerprint' => 'fingerprint',
                'assessment_type' => 'relevance',
                'progression_credit' => false,
                'evaluation' => ['status' => 'ready'],
                'learner_note' => 'private text copied into metadata',
            ],
        ])->save();
        $attachment = $this->attachment($submission, 'ai-inputs/work.png');

        self::assertTrue(app(ProjectSubmissionFileRetentionService::class)->purgeIfEligible($submission));

        $retired = $submission->fresh();
        foreach (['submission_text', 'submission_file', 'original_file_name', 'mime_type', 'file_size'] as $field) {
            self::assertNull($retired->{$field}, $field);
        }
        self::assertSame(
            ['request_fingerprint', 'assessment_type', 'progression_credit', 'evaluation', 'files_purged_at'],
            array_keys($retired->submission_metadata)
        );
        self::assertSame(ProjectSubmission::STATUS_NEEDS_RESUBMISSION, $retired->review_status);
        self::assertNull(AiInputAttachment::query()->find($attachment->id));

        // The worker checks references again before deleting the bytes.
        $ledger = AccountFileDeletion::query()->get();
        self::assertEqualsCanonicalizing($files, $ledger->map(
            static fn (AccountFileDeletion $row): array => ['disk' => $row->disk, 'path' => $row->path]
        )->all());
        Queue::assertPushed(DeleteAccountFile::class, count($files));
        foreach ($ledger as $row) {
            Storage::disk($row->disk)->assertExists($row->path);
            (new DeleteAccountFile($row->id))->handle(app(StoredFileReferenceService::class));
            Storage::disk($row->disk)->assertMissing($row->path);
        }
    }

    public function test_owner_can_refresh_an_expired_attachment_link_until_the_submission_file_is_retired(): void
    {
        $submission = $this->submission(ProjectSubmission::STATUS_NEEDS_RESUBMISSION, null);
        $attachment = $this->attachment($submission, 'ai-inputs/student-work.png');
        $this->actingAs(User::findOrFail($submission->user_id), 'api');
        $metadata = '/api/v1/ai-input-attachments/'.$attachment->public_id;
        $first = $this->getJson($metadata)->assertOk()->json('data');
        self::assertSame('learner bytes', $this->get($first['download_url'])->assertOk()->streamedContent());

        $this->travelTo(Carbon::parse($first['download_url_expires_at'])->addSecond());
        $this->get($first['download_url'])->assertForbidden();
        $fresh = $this->getJson($metadata)->assertOk()->json('data.download_url');
        self::assertSame('learner bytes', $this->get($fresh)->assertOk()->streamedContent());

        self::assertTrue(app(ProjectSubmissionFileRetentionService::class)->purgeIfEligible($submission));
        $this->getJson($metadata)->assertNotFound();
        $this->get($fresh)->assertNotFound();
    }

    public function test_retention_preserves_file_references_when_the_cleanup_ledger_write_fails(): void
    {
        $submission = $this->submission(ProjectSubmission::STATUS_NEEDS_RESUBMISSION, null);
        $primary = 'projects/released-atomic.pdf';
        $attachmentPath = 'ai-inputs/released-atomic.png';
        Storage::disk('local')->put($primary, 'learner bytes');
        $submission->forceFill(['submission_file' => $primary])->save();
        $attachment = $this->attachment($submission, $attachmentPath);

        $outage = new \RuntimeException('Synthetic cleanup ledger outage');
        $admissions = 0;
        AccountFileDeletion::creating(static function () use (&$admissions, $outage): void {
            if (++$admissions === 2) {
                throw $outage;
            }
        });

        $retention = app(ProjectSubmissionFileRetentionService::class);
        try {
            $retention->purgeIfEligible($submission);
            self::fail('The cleanup ledger did not accept the released file.');
        } catch (\RuntimeException $exception) {
            self::assertSame($outage, $exception);
        }
        self::assertSame($primary, $submission->fresh()->submission_file);
        self::assertNull(data_get($submission->fresh()->submission_metadata, 'files_purged_at'));
        self::assertNotNull($attachment->fresh());
        self::assertSame(0, AccountFileDeletion::query()->count());
        Queue::assertNothingPushed();
        Storage::disk('local')->assertExists([$primary, $attachmentPath]);

        self::assertSame(1, $retention->purgeExpiredTerminalFailures(10));
        self::assertSame(0, $retention->purgeExpiredTerminalFailures(10));
        self::assertNull($submission->fresh()->submission_file);
        self::assertNull($attachment->fresh());
        $ledger = AccountFileDeletion::query()->get();
        self::assertEqualsCanonicalizing([$primary, $attachmentPath], $ledger->pluck('path')->all());
        Queue::assertPushed(DeleteAccountFile::class, 2);
        foreach ($ledger as $record) {
            $job = new DeleteAccountFile($record->id);
            $job->handle(app(StoredFileReferenceService::class));
            $job->handle(app(StoredFileReferenceService::class));
            self::assertSame(AccountFileDeletion::STATUS_COMPLETED, $record->fresh()->status);
            self::assertSame(1, $record->fresh()->attempts);
        }
        Storage::disk('local')->assertMissing([$primary, $attachmentPath]);
    }

    public function test_removing_project_payload_queues_one_cleanup_for_a_file_listed_twice(): void
    {
        $submission = $this->submission(ProjectSubmission::STATUS_PENDING, null);
        $path = 'projects/discarded-upload.png';
        $submission->forceFill(['submission_file' => $path])->save();
        $attachment = $this->attachment($submission, $path);
        $project = Project::query()->findOrFail($submission->project_id);

        $retention = app(ProjectSubmissionFileRetentionService::class);
        $retention->purgeForDeletedProject($project);
        $retention->purgeForDeletedProject($project);

        self::assertNull($submission->fresh());
        self::assertNull($attachment->fresh());
        $record = AccountFileDeletion::query()->sole();
        self::assertSame($path, $record->path);
        Queue::assertPushed(DeleteAccountFile::class, 1);
        Storage::disk('local')->assertExists($path);
        (new DeleteAccountFile($record->id))->handle(app(StoredFileReferenceService::class));
        Storage::disk('local')->assertMissing($path);
    }

    public function test_ai_rejections_keep_evidence_until_the_unrequested_appeal_window_expires(): void
    {
        $submission = $this->submission(ProjectSubmission::STATUS_NEEDS_RESUBMISSION, null);
        $metadata = (array) $submission->submission_metadata;
        $metadata['human_review_until'] = now()->addDay()->utc()->toIso8601String();
        $submission->forceFill([
            'review_source' => 'relevance_review',
            'submission_metadata' => $metadata,
        ])->save();
        $attachment = $this->attachment($submission, 'ai-inputs/appeal-evidence.png');
        $retention = app(ProjectSubmissionFileRetentionService::class);
        self::assertFalse($retention->purgeIfEligible($submission));
        self::assertSame(0, $retention->purgeExpiredTerminalFailures(10));
        self::assertNotNull($attachment->fresh());
        self::assertTrue($submission->fresh()->canRequestHumanReview());

        $this->travel(2)->days();
        self::assertSame(1, $retention->purgeExpiredTerminalFailures(10));
        self::assertNull($attachment->fresh());
        self::assertFalse($submission->fresh()->canRequestHumanReview());
    }

    public function test_sweep_rechecks_failure_age_after_a_retry_updates_a_selected_submission(): void
    {
        config(['retention.project_submission_failed_files_days' => 7]);
        $submission = $this->submission(ProjectSubmission::STATUS_PASSED, 'unavailable');
        $submission->refresh()->forceFill(['updated_at' => now()->subDays(8)])->save();
        $attachment = $this->attachment($submission, 'ai-inputs/renewed-failure.png');
        $renewed = false;
        DB::listen(function (QueryExecuted $query) use (&$renewed, $submission): void {
            $sql = str_replace(['"', '`'], '', $query->sql);
            if (! $renewed && str_contains($sql, 'select * from project_submissions where project_submissions.id =')) {
                $renewed = true;
                ProjectSubmission::query()->whereKey($submission->id)->update(['updated_at' => now()]);
            }
        });

        $retention = app(ProjectSubmissionFileRetentionService::class);
        self::assertSame(0, $retention->purgeExpiredTerminalFailures(10));
        self::assertTrue($renewed);
        self::assertSame('محاولة مرتبطة بالشعار', $submission->fresh()->submission_text);
        self::assertNotNull($attachment->fresh());
        self::assertSame(0, AccountFileDeletion::query()->count());

        $submission->refresh()->forceFill(['updated_at' => now()->subDays(8)])->save();
        self::assertSame(1, $retention->purgeExpiredTerminalFailures(10));
        self::assertNull($attachment->fresh());
    }

    public static function terminalReportReasons(): array
    {
        return array_map(fn (string $reason): array => [$reason], [
            'account_unavailable', 'project_context_missing', 'report_not_included', 'plan_budget_reached',
        ]);
    }

    #[DataProvider('terminalReportReasons')]
    public function test_current_failure_reason_owns_immediate_retirement_without_a_caller_override(string $reason): void
    {
        $submission = $this->submission(ProjectSubmission::STATUS_PASSED, 'unavailable');
        $metadata = $submission->submission_metadata;
        $metadata['ai_feedback']['reason'] = $reason;
        $submission->forceFill(['submission_metadata' => $metadata])->save();
        $retention = app(ProjectSubmissionFileRetentionService::class);
        self::assertTrue($retention->purgeIfEligible($submission));
        self::assertNull($submission->fresh()->submission_text);
    }

    /** @return array<string,array{string,?string,int,bool}> */
    public static function retentionStates(): array
    {
        return [
            'needs resubmission' => [ProjectSubmission::STATUS_NEEDS_RESUBMISSION, null, 0, true],
            'ready report' => [ProjectSubmission::STATUS_PASSED, 'ready', 0, true],
            'report not applicable' => [ProjectSubmission::STATUS_PASSED, 'not_applicable', 0, true],
            'queued report' => [ProjectSubmission::STATUS_PASSED, 'queued', 40, false],
            'retryable failed report' => [ProjectSubmission::STATUS_PASSED, 'unavailable', 2, false],
            'failed report past retention' => [ProjectSubmission::STATUS_PASSED, 'unavailable', 8, true],
            'pending review' => [ProjectSubmission::STATUS_PENDING, null, 40, false],
        ];
    }

    #[DataProvider('retentionStates')]
    public function test_retryable_reports_are_retained_but_terminal_files_are_bounded(
        string $review,
        ?string $report,
        int $ageDays,
        bool $purged
    ): void {
        config(['retention.project_submission_failed_files_days' => 7]);
        $submission = $this->submission($review, $report);
        $attachment = $this->attachment($submission, 'ai-inputs/'.$submission->public_id.'.png');
        $submission->forceFill(['updated_at' => now()->subDays($ageDays)])->save();

        self::assertSame(
            $purged ? 1 : 0,
            app(ProjectSubmissionFileRetentionService::class)->purgeExpiredTerminalFailures(10)
        );

        $after = $submission->fresh();
        if ($purged) {
            self::assertNull($after->submission_text);
            self::assertNotEmpty(data_get($after->submission_metadata, 'files_purged_at'));
            self::assertNull(AiInputAttachment::query()->find($attachment->id));
        } else {
            self::assertSame('محاولة مرتبطة بالشعار', $after->submission_text);
            self::assertNull(data_get($after->submission_metadata, 'files_purged_at'));
            self::assertNotNull(AiInputAttachment::query()->find($attachment->id));
            self::assertSame(0, AccountFileDeletion::query()->count());
        }
        self::assertSame($review, $after->review_status);
    }

    // Account deletion collects secondary submission files (metadata `files`
    // with their own storage_disk) and queues them in the deletion transaction:
    // AccountUploadedContentErasureTest::test_deletion_releases_all_owned_uploads_without_erasing_another_learners_content.

    private function attachment(ProjectSubmission $submission, string $path): AiInputAttachment
    {
        Storage::disk('local')->put($path, 'learner bytes');

        return AiInputAttachment::query()->create(['public_id' => (string) Str::uuid(),
            'user_id' => $submission->user_id, 'course_id' => $submission->evaluation_snapshot['course']['id'] ?? null,
            'client_upload_id' => (string) Str::uuid(), 'purpose' => 'project_submission',
            'owner_type' => AiInputAttachment::OWNER_PROJECT_SUBMISSION, 'owner_id' => $submission->id,
            'storage_disk' => 'local', 'storage_path' => $path,
            'original_file_name' => 'work.png', 'mime_type' => 'image/png', 'size_bytes' => 13,
            'sha256' => str_repeat('a', 64), 'status' => 'ready']);
    }

    private function submission(string $review, ?string $report): ProjectSubmission
    {
        $user = new User;
        $user->forceFill(['name' => 'Retention learner', 'email' => Str::uuid().'@test.rokn',
            'password' => bcrypt('test'), 'active' => true, 'role' => 'client'])->save();
        $course = Course::factory()->make();
        if (Schema::hasColumn('courses', 'tenant_id')) {
            $course->forceFill(['tenant_id' => 1]);
        }
        $course->save();
        $project = Project::factory()->create(['requirements_text_ar' => 'صمم شعار شجرة', 'requirements_text_en' => 'Draw a tree']);
        $module = CourseModule::query()->create(['course_id' => $course->id, 'title_ar' => 'الوحدة', 'order' => 1]);
        $section = CourseSection::factory()->project()->create(['course_id' => $course->id, 'module_id' => $module->id,
            'sectionable_type' => Project::class, 'sectionable_id' => $project->id]);
        // A report-enabled plan: a passed attempt keeps its input until the
        // report lifecycle is terminal.
        $plan = CourseAccessPlan::query()->create(['course_id' => $course->id, 'code' => 'guided',
            'name_ar' => 'تعلم', 'price_coins' => 100, 'minimum_paid_coins' => 100,
            'project_feedback_level' => 'report', 'project_feedback_token_budget' => 4000,
            'project_feedback_budget_usd' => '.200000', 'project_feedback_reserve_usd' => '.020000']);
        $terms = app(CourseAccessPlanService::class)->snapshot($plan->fresh());
        $order = Order::query()->create(['user_id' => $user->id, 'course_id' => $course->id,
            'access_plan_id' => $plan->id, 'access_plan_snapshot' => $terms,
            'payment_method' => Order::PAYMENT_METHOD_WALLET_COINS, 'amount' => 100,
            'final_amount' => 100, 'total_coins' => 100, 'paid_coins' => 100, 'reward_coins' => 0,
            'status' => Order::STATUS_APPROVED, 'financial_status' => Order::FINANCIAL_SETTLED, 'approved_at' => now()]);
        $transaction = WalletTransaction::query()->create(['public_id' => (string) Str::uuid(),
            'user_id' => $user->id, 'direction' => 'debit', 'category' => 'course_purchase', 'bucket' => 'paid',
            'amount' => 100, 'paid_amount' => 100, 'reward_amount' => 0, 'balance_after' => 0,
            'paid_balance_after' => 0, 'reward_balance_after' => 0, 'source_type' => Course::class,
            'source_id' => $course->id, 'idempotency_key' => 'retention-test:'.$order->id,
            'metadata' => ['order_id' => $order->id], 'occurred_at' => now()]);
        $order->forceFill(['wallet_transaction_id' => $transaction->id])->save();
        $enrollment = new CourseEnrollment;
        if (Schema::hasColumn('course_enrollments', 'tenant_id')) {
            $enrollment->forceFill(['tenant_id' => 1]);
        }
        $enrollment->forceFill(['user_id' => $user->id, 'course_id' => $course->id,
            'order_id' => $order->id, 'access_plan_order_id' => $order->id,
            'access_plan_id' => $plan->id, 'access_plan_snapshot' => $terms,
            'is_active' => true, 'enrolled_at' => now()])->save();

        return ProjectSubmission::query()->create(['public_id' => (string) Str::uuid(),
            'user_id' => $user->id, 'project_id' => $project->id, 'idempotency_key' => (string) Str::uuid(),
            'submission_text' => 'محاولة مرتبطة بالشعار',
            'submission_metadata' => $report === null ? [] : ['ai_feedback' => ['status' => $report]],
            'evaluation_snapshot' => ProjectSubmissionEvaluationSnapshot::capture($project, $section, $enrollment, $terms),
            'effort_status' => 'valid', 'review_status' => $review, 'review_source' => 'ai',
            'submitted_at' => now()->subMinutes(10),
            'reviewed_at' => $review === ProjectSubmission::STATUS_PENDING ? null : now()->subMinutes(5)])->fresh();
    }
}
