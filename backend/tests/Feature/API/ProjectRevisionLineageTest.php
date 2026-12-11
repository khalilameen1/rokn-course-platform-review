<?php

declare(strict_types=1);

namespace Tests\Feature\API;

use App\Filament\Resources\ProjectSubmissionResource\Pages\ViewProjectSubmission;
use App\Http\Middleware\AppFrontNameSpace;
use App\Jobs\EvaluateProjectSubmission;
use App\Jobs\GenerateProjectFeedback;
use App\Jobs\GenerateProjectFeedbackReply;
use App\Jobs\ProcessInternalSignal;
use App\Models\AiUsageEvent;
use App\Models\Course;
use App\Models\CourseAuthoringRevision;
use App\Models\CourseEnrollment;
use App\Models\CourseModule;
use App\Models\CourseSection;
use App\Models\Lesson;
use App\Models\LessonMediaState;
use App\Models\LessonWatchEvidence;
use App\Models\Project;
use App\Models\ProjectSubmission;
use App\Models\User;
use App\Services\AdminProductAnalyticsReadService;
use App\Services\AdminProjectSubmissionReviewReadService;
use App\Services\AiConsentService;
use App\Services\CourseCompletionService;
use App\Services\CoursePublishingService;
use App\Services\CourseStagedAuthoringService;
use App\Services\ProjectSubmissionOrchestrator;
use App\Services\ProjectSubmissionReviewService;
use Filament\Facades\Filament;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class ProjectRevisionLineageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([AppFrontNameSpace::class]);
        config()->set('product_features.definitions.project_uploads.default_enabled', true);
        Bus::fake();
        Http::preventStrayRequests();
    }

    public static function projectStatusReads(): array
    {
        return [
            'project details' => ['project'],
            'submission status' => ['submission'],
        ];
    }

    public function test_pending_submission_is_acknowledged_by_server_id_without_aliasing_a_second_device_key(): void
    {
        [$student, , $project] = $this->fixture();
        $url = "/api/v1/projects/{$project->id}/submissions";
        $firstKey = (string) Str::uuid();
        $secondKey = (string) Str::uuid();
        $this->actingAs($student, 'api');
        $first = $this->postJson($url, [
            'submission_text' => 'نفذت المحاولة الأولى وسجلت خطوات التطبيق والنتيجة.',
            'client_submission_id' => $firstKey,
        ])->assertAccepted();
        $id = $first->json('data.id');

        $this->postJson($url, [
            'submission_text' => 'هذه محاولة مختلفة أعددتها على الجهاز الثاني.',
            'client_submission_id' => $secondKey,
        ])->assertAccepted()->assertJsonPath('data.id', $id);
        $this->getJson($url.'/lookup?'.http_build_query(['client_submission_id' => $secondKey]))
            ->assertNotFound();
        $this->getJson('/api/v1/project-submissions/'.$id)
            ->assertOk()->assertJsonPath('data.submission_status', 'evaluating');
        self::assertSame(1, ProjectSubmission::query()->count());
    }

    public function test_report_keeps_a_legacy_attempt_when_publication_archives_its_removed_project(): void
    {
        [$student, $course, $project] = $this->fixture();
        $attempt = ProjectSubmission::query()->create([
            'public_id' => (string) Str::uuid(),
            'user_id' => $student->id,
            'project_id' => $project->id,
            'idempotency_key' => (string) Str::uuid(),
            'review_status' => ProjectSubmission::STATUS_PASSED,
            'submitted_at' => now()->subDay(),
            'reviewed_at' => now(),
        ]);
        $reports = app(AdminProductAnalyticsReadService::class);
        $totals = static fn (int $courseId): array => collect($reports->report($courseId, 'all')['analytics']['activity'])
            ->whereIn('event', ['project_submitted', 'project_passed'])->pluck('total', 'event')->all();
        $expected = ['project_submitted' => 1, 'project_passed' => 1];
        self::assertSame($expected, $totals($course->id));

        $this->publish($course, 'delete');
        $archive = CourseAuthoringRevision::query()->where('canonical_course_id', $course->id)->sole();
        self::assertSame(CourseAuthoringRevision::ARCHIVED, $archive->status);
        self::assertSame((int) $archive->revision_course_id, (int) $project->section()->value('course_id'));
        self::assertNull($attempt->fresh()->evaluation_snapshot);
        $archive->update(['retain_until' => now()->subDay()]);

        self::assertSame($expected, $totals($course->id));
        self::assertSame($expected, $totals((int) $archive->revision_course_id));
        Http::assertNothingSent();
    }

    #[DataProvider('projectStatusReads')]
    public function test_project_reads_leave_due_review_recovery_to_the_scheduled_command(string $read): void
    {
        [$student, , $project] = $this->fixture();
        $requestId = (string) Str::uuid();
        $submission = ProjectSubmission::query()->create([
            'public_id' => (string) Str::uuid(),
            'user_id' => $student->id,
            'project_id' => $project->id,
            'idempotency_key' => (string) Str::uuid(),
            'review_status' => ProjectSubmission::STATUS_PENDING,
            'submission_metadata' => ['evaluation' => ['status' => 'queued', 'request_id' => $requestId]],
            'submitted_at' => now()->subMinutes(2),
            'auto_pass_at' => now()->subMinute(),
        ]);
        $before = $submission->fresh()->getRawOriginal();
        $url = $read === 'project'
            ? '/api/v1/projects/'.$project->id
            : '/api/v1/project-submissions/'.$submission->public_id;
        $payload = $read === 'project' ? 'data.latest_submission' : 'data';

        $this->actingAs($student, 'api');
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->getJson($url)->assertOk()
                ->assertJsonPath($payload.'.id', $submission->public_id)
                ->assertJsonPath($payload.'.submission_status', 'evaluating');
            self::assertSame($before, $submission->fresh()->getRawOriginal());
        }
        Bus::assertNotDispatched(EvaluateProjectSubmission::class);
        self::assertSame(0, AiUsageEvent::query()->count());

        $this->artisan('projects:finalize-pending')->assertSuccessful();
        $this->artisan('projects:finalize-pending')->assertSuccessful();

        Bus::assertDispatchedTimes(EvaluateProjectSubmission::class, 1);
        Bus::assertDispatched(
            EvaluateProjectSubmission::class,
            fn (EvaluateProjectSubmission $job): bool => $job->submissionId === $submission->id
        );
        $recovered = $submission->fresh();
        self::assertTrue($recovered->auto_pass_at->isFuture());
        self::assertSame($requestId, data_get($recovered->submission_metadata, 'evaluation.request_id'));
        self::assertSame(ProjectSubmission::STATUS_PENDING, $recovered->review_status);
        Http::assertNothingSent();
    }

    public static function publications(): array
    {
        return [
            'survives one publication' => [1, 'keep'],
            'survives two publications' => [2, 'keep'],
            'deleted in first publication' => [1, 'delete'],
            'deleted after an earlier surviving publication' => [2, 'delete'],
            'retyped in first publication' => [1, 'retype'],
            'retyped after an earlier surviving publication' => [2, 'retype'],
        ];
    }

    public static function supersededReviewStates(): array
    {
        return [
            'new appeal refused' => [false],
            'legacy appeal already pending' => [true],
        ];
    }

    #[DataProvider('supersededReviewStates')]
    public function test_a_superseded_human_review_does_not_block_the_next_attempt(bool $legacyAppeal): void
    {
        [$student, $course, $source] = $this->fixture();
        $reviews = app(ProjectSubmissionReviewService::class);
        $this->actingAs($student, 'api');
        $submit = function (int $projectId): ProjectSubmission {
            $response = $this->postJson("/api/v1/projects/{$projectId}/submissions", [
                'submission_text' => 'نفذت المشروع وسجلت خطوات التطبيق والنتيجة في هذا التسليم.',
                'client_submission_id' => (string) Str::uuid(),
            ])->assertAccepted();

            return ProjectSubmission::query()->where('public_id', $response->json('data.id'))->firstOrFail();
        };
        $reject = fn (ProjectSubmission $submission): ProjectSubmission => $reviews->applyEvaluationOutcome(
            $submission,
            data_get($submission->submission_metadata, 'evaluation.request_id'),
            false,
            'المحاولة تحتاج تطبيق آخر خطوة',
        );

        $old = $reject($submit($source->id));
        $appealUrl = "/api/v1/project-submissions/{$old->public_id}/review/request-human";
        $this->getJson("/api/v1/project-submissions/{$old->public_id}")->assertOk()
            ->assertJsonPath('data.human_review_endpoint', $appealUrl);
        $currentProjectId = (int) $this->publish($course)->sectionable_id;
        $current = $reject($submit($currentProjectId));
        self::assertNotSame($old->id, $current->id);

        $staleStatus = $this->getJson("/api/v1/project-submissions/{$old->public_id}")->assertOk();
        $staleAppeal = $this->postJson($appealUrl);
        self::assertSame(ProjectSubmission::STATUS_NEEDS_RESUBMISSION, $old->fresh()->review_status);
        if ($legacyAppeal) {
            // The previous release accepted this late appeal against the archived project ID.
            $metadata = $old->submission_metadata;
            $metadata['human_review_requested_at'] = now()->toIso8601String();
            $old->forceFill([
                'review_status' => ProjectSubmission::STATUS_PENDING,
                'submission_metadata' => $metadata,
                'auto_pass_at' => null,
            ])->save();
        }
        $before = $old->fresh()->getRawOriginal();
        $next = $submit($currentProjectId);

        $staleAppeal->assertConflict()->assertJsonPath('code', 'human_review_unavailable');
        $staleStatus->assertJsonPath('data.human_review_endpoint', null);
        self::assertGreaterThan($current->id, $next->id);
        self::assertSame($currentProjectId, (int) $next->project_id);
        self::assertSame($next->id, $submit($currentProjectId)->id);
        self::assertSame($before, $old->fresh()->getRawOriginal());
        self::assertSame(3, ProjectSubmission::query()->count());
        Http::assertNothingSent();
    }

    public function test_staff_and_dashboard_use_the_latest_attempt_across_published_revisions(): void
    {
        [$student, $course, $source] = $this->fixture();
        $staff = User::query()->forceCreate([
            'name_ar' => 'فريق ركن', 'email' => Str::uuid().'@example.test',
            'role' => 'admin', 'active' => true,
        ]);
        $original = ProjectSubmission::query()->create([
            'public_id' => (string) Str::uuid(),
            'user_id' => $student->id,
            'project_id' => $source->id,
            'idempotency_key' => (string) Str::uuid(),
            'review_status' => ProjectSubmission::STATUS_PENDING,
            'submitted_at' => now(),
        ]);
        $current = $original->replicate(['public_id', 'idempotency_key']);
        $current->forceFill([
            'public_id' => (string) Str::uuid(),
            'project_id' => $this->publish($course)->sectionable_id,
            'idempotency_key' => (string) Str::uuid(),
        ])->save();

        $read = app(AdminProjectSubmissionReviewReadService::class);
        $reviews = app(ProjectSubmissionReviewService::class);
        $oldView = $read->show($original, true);
        $errors = null;
        try {
            $reviews->reviewByStaff($original, $staff, false, 'راجع خطوات المشروع');
        } catch (ValidationException $exception) {
            $errors = $exception->errors();
        }
        self::assertSame(['هذه محاولة قديمة. راجع أحدث محاولة للطالب قبل تسجيل القرار.'], $errors['submission'] ?? null);
        self::assertFalse($oldView['isLatestAttempt']);
        self::assertTrue($read->show($current, true)['isLatestAttempt']);
        self::assertSame(ProjectSubmission::STATUS_PENDING, $original->fresh()->review_status);
        self::assertSame(ProjectSubmission::STATUS_NEEDS_RESUBMISSION, $reviews->reviewByStaff(
            $current, $staff, false, 'راجع خطوات المشروع'
        )->review_status);
    }

    public function test_open_staff_review_unlocks_the_current_learner_map_after_publication(): void
    {
        [$student, $course, $project] = $this->fixture();
        $staff = User::query()->forceCreate([
            'name_ar' => 'فريق ركن', 'email' => Str::uuid().'@example.test',
            'role' => 'admin', 'active' => true,
        ]);
        $nextModule = CourseModule::query()->create([
            'course_id' => $course->id, 'title_ar' => 'الوحدة التالية', 'order' => 2,
        ]);
        $mediaId = (string) Str::uuid();
        $lesson = Lesson::factory()->create([
            'list_id' => $course->id, 'is_opened' => false,
            'bunny_video_id' => $mediaId, 'video_source_type' => 'bunny',
        ]);
        $lesson->mediaState()->create([
            'provider' => 'bunny', 'provider_media_id' => $mediaId, 'status' => 'ready',
            'duration_seconds' => 60, 'last_reconciled_at' => now(),
        ]);
        CourseSection::factory()->lesson()->create([
            'course_id' => $course->id, 'module_id' => $nextModule->id,
            'sectionable_type' => Lesson::class, 'sectionable_id' => $lesson->id, 'order' => 1,
        ]);

        $this->actingAs($student, 'api');
        $submission = $this->postJson("/api/v1/projects/{$project->id}/submissions", [
            'submission_text' => 'نفذت المشروع وسجلت خطوات التطبيق والنتيجة في هذا التسليم.',
            'client_submission_id' => (string) Str::uuid(),
        ])->assertAccepted()->json('data.id');
        $courseUrl = "/api/v1/courses/{$course->id}/details";
        $projectInMap = 'data.modules.0.sections.0.content.latest_submission';
        $nextReel = 'data.modules.1.sections.0';
        $this->getJson($courseUrl)->assertOk()
            ->assertJsonPath($projectInMap.'.id', $submission)
            ->assertJsonPath($nextReel.'.lock_reason', 'module_project_not_passed');

        Filament::setCurrentPanel(Filament::getPanel('operations'));
        $this->actingAs($staff, 'web');
        $review = Livewire::test(ViewProjectSubmission::class, ['record' => $submission])
            ->assertActionVisible('pass')
            ->mountAction('pass');
        $current = $this->publish($course);
        self::assertNotSame((int) $project->id, (int) $current->sectionable_id);
        $review->setActionData(['feedback' => 'التنفيذ مستوفٍ للمتطلبات'])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertNotified('تم تسجيل قرار المراجعة');

        $this->actingAs($student, 'api');
        $this->getJson("/api/v1/projects/{$current->sectionable_id}")->assertOk()
            ->assertJsonPath('data.latest_submission.id', $submission)
            ->assertJsonPath('data.latest_submission.submission_status', 'passed');
        $this->getJson("/api/v1/project-submissions/{$submission}")->assertOk()
            ->assertJsonPath('data.submission_status', 'passed')
            ->assertJsonPath('data.feedback', 'التنفيذ مستوفٍ للمتطلبات');
        $this->getJson($courseUrl)->assertOk()
            ->assertJsonPath($projectInMap.'.id', $submission)
            ->assertJsonPath($projectInMap.'.submission_status', 'passed')
            ->assertJsonPath($nextReel.'.is_locked', false);
        self::assertSame(1, ProjectSubmission::query()->count());
        Http::assertNothingSent();
    }

    #[DataProvider('publications')]
    public function test_old_project_http_actions_identify_only_the_surviving_published_project(
        int $publications, string $lastChange
    ): void {
        [$student, $course, $source] = $this->fixture();
        $currentSection = null;
        for ($revision = 1; $revision <= $publications; $revision++) {
            $currentSection = $this->publish($course, $revision === $publications ? $lastChange : 'keep');
        }
        $currentProjectId = $lastChange === 'keep' ? (int) $currentSection->sectionable_id : null;
        $currentSectionId = $lastChange === 'keep' ? (int) $currentSection->id : null;

        $this->actingAs($student, 'api');
        $post = $this->postJson('/api/v1/projects/'.$source->id.'/submissions', [
            'submission_text' => 'نفذت المشروع وأريد مراجعة المتطلبات قبل تسليمه',
            'client_submission_id' => 'unsent-project-'.Str::uuid(),
        ]);
        $post->assertJsonPath('data.submission_admission_closed', true);
        foreach ([$post, $this->getJson('/api/v1/projects/'.$source->id)] as $response) {
            $response->assertStatus(409)->assertJsonPath('code', 'course_revision_changed')
                ->assertJsonStructure(['data' => ['source_project_id', 'current_project_id', 'current_section_id']])
                ->assertJsonPath('data.source_project_id', (int) $source->id)
                ->assertJsonPath('data.current_project_id', $currentProjectId)
                ->assertJsonPath('data.current_section_id', $currentSectionId)
                ->assertJsonPath('data.course_id', (int) $course->id)
                ->assertJsonPath('data.published_revision', (int) $course->fresh()->last_published_authoring_version)
                ->assertJsonPath('data.reload_endpoint', '/api/v1/courses/'.$course->id.'/details')
                ->assertJsonMissingPath('data.requirements_text');
        }
        if ($currentProjectId !== null) {
            $this->getJson('/api/v1/projects/'.$currentProjectId)->assertOk()
                ->assertJsonPath('data.id', $currentProjectId)
                ->assertJsonPath('data.requirements_text', 'متطلبات النسخة المنشورة '.$publications);
        }
        $this->getJson('/api/v1/projects/'.$source->id)->assertJsonMissingPath('data.submission_admission_closed');
        $this->assertNoSubmissionWork();
    }

    public static function unavailableEnrollments(): array
    {
        return ['revoked' => ['is_active', false], 'expired' => ['expires_at', '2000-01-01 00:00:00']];
    }

    #[DataProvider('unavailableEnrollments')]
    public function test_lineage_is_not_a_grant_to_read_or_submit_the_current_project(string $field, mixed $value): void
    {
        [$student, $course, $source, $enrollment] = $this->fixture();
        $currentSection = $this->publish($course);
        $currentProjectId = (int) $currentSection->sectionable_id;
        $enrollment->forceFill([$field => $value])->save();
        $this->actingAs($student, 'api');

        $this->getJson('/api/v1/projects/'.$source->id)->assertStatus(409)
            ->assertJsonPath('data.current_project_id', $currentProjectId)
            ->assertJsonMissingPath('data.requirements_text');
        $this->getJson('/api/v1/projects/'.$currentProjectId)->assertForbidden();
        $this->postJson('/api/v1/projects/'.$currentProjectId.'/submissions', [
            'submission_text' => 'نفذت المشروع وهذه ملاحظاتي على الحل النهائي',
            'client_submission_id' => 'unavailable-project-'.Str::uuid(),
        ])->assertForbidden()->assertJsonPath('data', null)
            ->assertJsonMissingPath('data.submission_admission_closed');
        $this->assertNoSubmissionWork();
    }

    public function test_publication_refusal_does_not_deny_an_already_accepted_receipt_or_repeat_its_work(): void
    {
        [$student, $course, $source] = $this->fixture();
        $input = [
            'submission_text' => 'نفذت جميع خطوات المشروع وأرفقت وصفًا واضحًا للنتيجة وطريقة التنفيذ',
            'client_submission_id' => 'original-project-'.Str::uuid(),
        ];
        $this->actingAs($student, 'api');
        $accepted = $this->postJson('/api/v1/projects/'.$source->id.'/submissions', $input)->assertAccepted();
        $submission = ProjectSubmission::query()->sole();
        self::assertSame($accepted->json('data.id'), $submission->public_id);
        $before = $submission->getRawOriginal();
        $currentSection = $this->publish($course);
        Bus::fake();

        // The old POST is now refused before admission/replay. That refusal
        // concerns this POST only; the exact-key read receipt remains valid.
        $this->postJson('/api/v1/projects/'.$source->id.'/submissions', $input)->assertStatus(409)
            ->assertJsonPath('data.source_project_id', (int) $source->id)
            ->assertJsonPath('data.current_project_id', (int) $currentSection->sectionable_id);
        $this->getJson('/api/v1/projects/'.$source->id.'/submissions/lookup?'.http_build_query([
            'client_submission_id' => $input['client_submission_id'],
        ]))->assertOk()->assertJsonPath('data.id', $submission->public_id)
            ->assertJsonPath('data.project_id', (int) $source->id)
            ->assertJsonPath('data.client_submission_id', $input['client_submission_id']);
        $replay = app(ProjectSubmissionOrchestrator::class)->submit(
            $student, $source->fresh(), $input['submission_text'], [], $input['client_submission_id'], []
        );
        self::assertSame('submitted', $replay['state']);
        self::assertSame($submission->id, $replay['submission']->id);
        self::assertSame($before, $submission->fresh()->getRawOriginal());
        self::assertSame(1, ProjectSubmission::query()->count());
        self::assertSame(0, AiUsageEvent::query()->count());
        Bus::assertNothingDispatched();
        Http::assertNothingSent();
    }

    public function test_guests_cannot_read_revision_lineage_or_submit(): void
    {
        [, $course, $source] = $this->fixture();
        $this->publish($course);
        $this->getJson('/api/v1/projects/'.$source->id)->assertUnauthorized();
        $this->postJson('/api/v1/projects/'.$source->id.'/submissions', [
            'submission_text' => 'نص المشروع محفوظ على الجهاز',
        ])->assertUnauthorized();
        $this->assertNoSubmissionWork();
    }

    public static function lineageReadActions(): array
    {
        return ['explicit refresh' => ['GET'], 'refused upload' => ['POST']];
    }

    #[DataProvider('lineageReadActions')]
    public function test_lineage_read_cannot_mistake_an_interleaved_publication_for_project_deletion(string $method): void
    {
        [$student, $course, $source] = $this->fixture();
        $firstCurrentSection = $this->publish($course);
        $locks = [];
        $this->observeSelects(function (Builder $query) use (&$locks): void {
            if ($query->lock !== null) {
                $locks[] = [$query->from, $query->lock];
            }
        });
        $injected = false;
        $nextSection = null;
        Event::listen('eloquent.retrieved: '.Project::class, function (Project $project) use (
            $course, $firstCurrentSection, &$locks, &$injected, &$nextSection
        ): void {
            if ($injected || (int) $project->id !== (int) $firstCurrentSection->sectionable_id) {
                return;
            }
            $injected = true;
            // Mapping selected project 42 but its section is not loaded yet.
            // A publisher without a conflicting read lock can move 42 into an
            // archive here. With the lock, schedule publication after the read.
            if (! in_array(['courses', false], $locks, true)) {
                $nextSection = $this->publish($course);
            }
        });
        $this->actingAs($student, 'api');
        $url = '/api/v1/projects/'.$source->id;
        $response = $method === 'GET'
            ? $this->getJson($url)
            : $this->postJson($url.'/submissions', ['submission_text' => 'نفذت المشروع وهذه ملاحظاتي']);
        self::assertTrue($injected);
        $expectedSection = $nextSection ?? $firstCurrentSection;
        $response->assertStatus(409)
            ->assertJsonPath('data.current_project_id', (int) $expectedSection->sectionable_id)
            ->assertJsonPath('data.current_section_id', (int) $expectedSection->id)
            ->assertJsonPath('data.published_revision', (int) $course->fresh()->last_published_authoring_version);
        self::assertSame([['courses', false]], $locks, 'A lineage read needs only the short shared course lock, never a learner lock.');
        if ($method === 'POST') {
            $response->assertJsonPath('data.submission_admission_closed', true);
        } else {
            $response->assertJsonMissingPath('data.submission_admission_closed');
        }

        $nextSection ??= $this->publish($course);
        $this->getJson($url)->assertStatus(409)
            ->assertJsonPath('data.current_project_id', (int) $nextSection->sectionable_id)
            ->assertJsonPath('data.current_section_id', (int) $nextSection->id)
            ->assertJsonPath('data.published_revision', (int) $course->fresh()->last_published_authoring_version);
        $this->assertNoSubmissionWork();
    }

    public function test_publication_cannot_report_a_missing_receipt_while_old_admission_can_still_commit(): void
    {
        [$student, $course, $source] = $this->fixture();
        $input = [
            'submission_text' => 'نفذت جميع خطوات المشروع وأوضحت طريقة التنفيذ والنتيجة النهائية',
            'client_submission_id' => 'late-original-'.Str::uuid(),
        ];
        $locks = [];
        $this->observeSelects(function (Builder $query) use (&$locks): void {
            if ($query->lock !== null) {
                $locks[] = [$query->from, $query->lock];
            }
        });
        $interleaved = false;
        $lookupAtPublication = null;
        $publishAndLookup = function () use ($course, $source, $input, &$lookupAtPublication): void {
            $this->publish($course);
            $this->postJson('/api/v1/projects/'.$source->id.'/submissions', $input)
                ->assertStatus(409)->assertJsonPath('code', 'course_revision_changed');
            $lookupAtPublication = $this->getJson('/api/v1/projects/'.$source->id.'/submissions/lookup?'.http_build_query([
                'client_submission_id' => $input['client_submission_id'],
            ]))->status();
        };
        Event::listen('eloquent.retrieved: '.CourseSection::class, function (CourseSection $section) use (
            $source, &$locks, &$interleaved, $publishAndLookup
        ): void {
            if ($interleaved || (int) $section->sectionable_id !== (int) $source->id
                || $section->sectionable_type !== Project::class
                || ! in_array(['users', true], $locks, true)) {
                return;
            }
            $interleaved = true;
            // SQLite does not enforce row locks. This controlled scheduler
            // publishes here only when no requested course lock excludes it;
            // otherwise publication waits until the HTTP admission completes.
            if (! in_array(['courses', false], $locks, true)) {
                $publishAndLookup();
            }
        });

        $this->actingAs($student, 'api');
        $original = $this->postJson('/api/v1/projects/'.$source->id.'/submissions', $input);
        if ($lookupAtPublication === null) {
            $publishAndLookup();
        }
        self::assertTrue($interleaved);
        self::assertFalse(
            $lookupAtPublication === 404 && $original->status() === 202,
            'A revision refusal plus missing receipt must not be followed by late acceptance of the original POST.'
        );
        $original->assertAccepted();
        self::assertSame(200, $lookupAtPublication);
        self::assertSame([['users', true], ['courses', false]], array_slice($locks, 0, 2));
        self::assertSame(1, ProjectSubmission::query()->count());
        self::assertSame(0, AiUsageEvent::query()->count());
        Http::assertNothingSent();
    }

    public function test_publication_winning_before_the_admission_lock_rejects_the_captured_old_project(): void
    {
        [$student, $course, $source] = $this->fixture();
        $published = false;
        $captured = false;
        Event::listen('eloquent.retrieved: '.Project::class, function (Project $project) use ($source, &$captured): void {
            if ((int) $project->id === (int) $source->id) {
                $captured = true;
            }
        });
        DB::connection()->beforeStartingTransaction(function () use ($course, &$published, &$captured): void {
            if (! $published && $captured) {
                $published = true;
                // The upload/controller already captured the old project.
                // Publish before admission begins, not inside its rollback
                // savepoint: this models a separately committed publication.
                $this->publish($course);
            }
        });
        $this->actingAs($student, 'api')->postJson('/api/v1/projects/'.$source->id.'/submissions', [
            'submission_text' => 'نفذت جميع خطوات المشروع وأوضحت طريقة التنفيذ والنتيجة النهائية',
            'client_submission_id' => 'publication-first-'.Str::uuid(),
        ])->assertStatus(409)->assertJsonPath('code', 'course_revision_changed')
            ->assertJsonPath('data.source_project_id', (int) $source->id)
            ->assertJsonPath('data.current_project_id', (int) $course->fresh()->sections()->firstOrFail()->sectionable_id)
            ->assertJsonPath('data.submission_admission_closed', true);
        self::assertTrue($published);
        $this->assertNoSubmissionWork();
    }

    public function test_completion_takes_the_same_learner_then_course_order_without_completing_a_project(): void
    {
        [$student, $course, $source] = $this->fixture();
        $locks = [];
        $this->observeSelects(function (Builder $query) use (&$locks): void {
            if ($query->lock !== null) {
                $locks[] = [$query->from, $query->lock];
            }
        });
        $result = app(CourseCompletionService::class)->complete($student, (int) $course->id, (int) $source->section->id);
        self::assertSame(409, $result['status']);
        self::assertSame('project_submission_required', $result['code']);
        // Learner exclusive, then the course in share mode (publish holds it exclusively).
        self::assertSame([['users', true], ['courses', false]], array_slice($locks, 0, 2));
        self::assertSame(0, DB::table('student_section_progress')->count());
        $this->assertNoSubmissionWork();
    }

    public function test_completion_still_requires_evidence_and_replays_success_in_the_same_lock_order(): void
    {
        [$student, $course, $project] = $this->fixture();
        $lesson = Lesson::query()->create(['list_id' => $course->id, 'name_ar' => 'الدرس']);
        $section = CourseSection::query()->create([
            'course_id' => $course->id, 'module_id' => $project->section->module_id,
            'title_ar' => 'الدرس', 'sectionable_type' => Lesson::class,
            'sectionable_id' => $lesson->id, 'order' => 0,
        ]);
        LessonMediaState::query()->create(['lesson_id' => $lesson->id, 'duration_seconds' => 60, 'status' => 'ready']);
        $locks = [];
        $this->observeSelects(function (Builder $query) use (&$locks): void {
            if ($query->lock !== null) {
                $locks[] = [$query->from, $query->lock];
            }
        });
        $this->actingAs($student, 'api');
        $url = '/api/v1/courses/'.$course->id.'/sections/'.$section->id.'/complete';
        $this->postJson($url)->assertStatus(409)->assertJsonPath('code', 'verified_watch_required');
        self::assertSame([['users', true], ['courses', false]], array_slice($locks, 0, 2));
        self::assertSame(0, DB::table('student_section_progress')->count());
        LessonWatchEvidence::query()->create([
            'user_id' => $student->id, 'lesson_id' => $lesson->id, 'course_section_id' => $section->id,
            'duration_seconds' => 60, 'verified_seconds' => 60, 'completed_at' => now(),
        ]);
        foreach ([1, 2] as $attempt) {
            $locks = [];
            $this->postJson($url)->assertOk()->assertJsonPath('data.section.is_completed', true);
            // The replay of an already-completed section (course still has a
            // pending project) is a pure read and takes no learner/course lock.
            self::assertSame(
                $attempt === 1 ? [['users', true], ['courses', false]] : [],
                array_slice($locks, 0, 2)
            );
            self::assertSame(1, DB::table('student_section_progress')->count());
        }
        $this->assertNoSubmissionWork();
    }

    private function observeSelects(\Closure $observe): void
    {
        $connection = DB::connection();
        $connection->setQueryGrammar(new class($connection, $observe) extends SQLiteGrammar
        {
            public function __construct(Connection $connection, private \Closure $observe)
            {
                parent::__construct($connection);
            }

            public function compileSelect(Builder $query)
            {
                ($this->observe)($query);

                return parent::compileSelect($query);
            }
        });
    }

    private function assertNoSubmissionWork(): void
    {
        self::assertSame(0, ProjectSubmission::query()->count());
        self::assertSame(0, AiUsageEvent::query()->count());
        // Publishing itself queues the watch-history merge; nothing else may run.
        foreach ([EvaluateProjectSubmission::class, GenerateProjectFeedback::class, GenerateProjectFeedbackReply::class] as $job) {
            Bus::assertNotDispatched($job);
        }
        Bus::assertNotDispatched(
            ProcessInternalSignal::class,
            fn (ProcessInternalSignal $job): bool => $job->signalType !== 'course.watch_history.canonicalize'
        );
        Http::assertNothingSent();
    }

    /** @return array{User,Course,Project,CourseEnrollment} */
    private function fixture(): array
    {
        $student = new User;
        $student->forceFill([
            'name_ar' => 'طالب المشروع', 'email' => Str::uuid().'@example.test',
            'role' => 'client', 'active' => true,
        ])->save();
        app(AiConsentService::class)->record($student, true);
        $course = new Course;
        $course->forceFill([
            ...(Schema::hasColumn('courses', 'tenant_id') ? ['tenant_id' => 1] : []),
            'name_ar' => 'كورس المشروع', 'description_ar' => 'وصف الكورس',
            'price' => 800, 'is_coming_soon' => false, 'is_catalog_visible' => true,
            'authoring_version' => 4, 'last_published_authoring_version' => 4, 'published_at' => now(),
        ])->save();
        $module = CourseModule::query()->create(['course_id' => $course->id, 'title_ar' => 'الوحدة', 'order' => 1]);
        $project = Project::query()->create([
            'requirements_text_ar' => 'متطلبات النسخة الأصلية', 'submission_text_enabled' => true,
            'submission_allowed_mime_types' => ['image/jpeg'],
        ]);
        CourseSection::query()->create([
            'course_id' => $course->id, 'module_id' => $module->id, 'title_ar' => 'المشروع',
            'sectionable_type' => Project::class, 'sectionable_id' => $project->id, 'order' => 1,
        ]);
        $enrollment = new CourseEnrollment;
        $enrollment->forceFill([
            ...(Schema::hasColumn('course_enrollments', 'tenant_id') ? ['tenant_id' => 1] : []),
            'user_id' => $student->id, 'course_id' => $course->id, 'is_active' => true,
            'enrolled_at' => now(), 'access_granted_at' => now(),
        ])->save();

        return [$student, $course, $project, $enrollment];
    }

    private function publish(Course $course, string $change = 'keep'): CourseSection
    {
        // Exercise the real clone, graph swap and surviving-entity mapping.
        // Video/cover readiness is independent of this HTTP lineage contract.
        $audit = Mockery::mock(CoursePublishingService::class);
        $audit->shouldReceive('audit')->once()->andReturn(['ready' => true, 'issues' => []]);
        $revisions = $this->app->makeWith(CourseStagedAuthoringService::class, ['publishing' => $audit]);
        $draft = $revisions->draftFor($course->fresh());
        $section = $draft->sections()->where('sectionable_type', Project::class)->firstOrFail();
        $project = $section->sectionable;
        if ($change === 'delete') {
            $section->delete();
        } elseif ($change === 'retype') {
            $lesson = Lesson::query()->create(['list_id' => $draft->id, 'name_ar' => 'محتوى بديل']);
            $section->forceFill(['sectionable_type' => Lesson::class, 'sectionable_id' => $lesson->id])->save();
        } else {
            $project->forceFill([
                'requirements_text_ar' => 'متطلبات النسخة المنشورة '.((int) $course->fresh()->last_published_authoring_version - 3),
            ])->save();
        }
        $revisions->publish($draft->fresh(), (int) $draft->fresh()->authoring_version, true);

        return $section;
    }
}
