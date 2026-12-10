<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Middleware\AppFrontNameSpace;
use App\Http\Resources\CertificateResource;
use App\Models\Certificate;
use App\Models\Course;
use App\Models\CourseAuthoringRevision;
use App\Models\CourseEnrollment;
use App\Models\CourseModule;
use App\Models\CourseSection;
use App\Models\PortfolioItem;
use App\Models\PortfolioMedia;
use App\Models\Project;
use App\Models\ProjectSubmission;
use App\Models\User;
use App\Services\BunnyDeliveryService;
use App\Services\CertificateIssuanceSnapshotService;
use App\Services\CertificateQrDestinationService;
use App\Services\CertificateService;
use App\Services\CertificateTextTemplateService;
use App\Services\PortfolioMediaMutationService;
use App\Services\PortfolioReviewReadService;
use App\Services\ProductAnalyticsService;
use App\Support\ReportPeriod;
use App\Support\RoknPublicUrl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\CertificateSnapshot;
use Tests\Support\RecordsRowLocks;
use Tests\TestCase;

final class CertificateIssuanceSnapshotTest extends TestCase
{
    use RecordsRowLocks;
    use RefreshDatabase;

    public function test_all_legacy_keys_use_the_same_new_prefix_without_fabricating_projects(): void
    {
        $user = $this->student();
        $course = $this->course();
        foreach (['completion', 'knowledge', 'applied', 'skills', 'projects'] as $key) {
            $course->forceFill(['certificate_text_template_key' => $key])->save();
            $snapshot = $this->snapshot($user, $course);
            self::assertSame($key, $snapshot['certificate_text_template_key']);
            self::assertSame('أتم كورس', $snapshot['certificate_text']);
            self::assertSame('', $snapshot['certificate_completion_text']);
            self::assertSame([], $snapshot['certificate_project_evidence']);
            self::assertSame('certificate', $snapshot['certificate_qr_snapshot']['type']);
        }
        self::assertNull($user->fresh()->portfolio_slug);
        $course->certificate_text_template_key = 'unrecognized';
        self::assertNull(app(CertificateIssuanceSnapshotService::class)
            ->forIssuance($user, $course, (string) Str::uuid()));
    }

    public function test_authoring_preview_uses_actual_passage_projects_not_the_selected_key(): void
    {
        $course = $this->course('مشروع تخرج فقط');
        $course->forceFill(['certificate_text_template_key' => 'projects'])->save();
        $this->project($course, true);
        $service = app(CertificateIssuanceSnapshotService::class);
        self::assertSame('', $service->forPreview($course)['certificate_completion_text']);
        $this->project($course);
        $course->forceFill(['certificate_text_template_key' => 'knowledge'])->save();
        self::assertSame('واجتاز مشروعاته', $service->forPreview($course)['certificate_completion_text']);
        self::assertSame('أتم كورس', $service->forPreview($course)['certificate_text']);
        self::assertSame('editorial_v3', $service->forPreview($course)['certificate_design_version']);
    }

    public function test_claim_requires_every_project_to_have_passed_before_earned_completion(): void
    {
        $user = $this->student();
        $course = $this->course();
        $this->earned($user, $course);
        $passage = $this->project($course);
        $graduation = $this->project($course, true);
        $passed = $this->submission($user, $passage);
        self::assertSame('', $this->snapshot($user, $course)['certificate_completion_text']);

        $graduated = $this->submission($user, $graduation);
        $snapshot = $this->snapshot($user, $course);
        self::assertSame('واجتاز مشروعاته', $snapshot['certificate_completion_text']);
        self::assertSame(1, $snapshot['certificate_curriculum_revision']);
        self::assertEqualsCanonicalizing([
            ['project_id' => (int) $passage->id, 'submission_id' => (int) $passed->id],
            ['project_id' => (int) $graduation->id, 'submission_id' => (int) $graduated->id],
        ], $snapshot['certificate_project_evidence']);
    }

    public function test_other_learners_progress_and_unreviewed_or_late_results_are_not_evidence(): void
    {
        $user = $this->student();
        $course = $this->course();
        $this->earned($user, $course);
        $project = $this->project($course);
        $this->submission($this->student(), $project);
        self::assertSame('', $this->snapshot($user, $course)['certificate_completion_text']);

        $submission = $this->submission($user, $project);
        $submission->forceFill(['reviewed_at' => now()])->save();
        self::assertSame('', $this->snapshot($user, $course)['certificate_completion_text']);
        $submission->forceFill(['reviewed_at' => null])->save();
        self::assertSame('', $this->snapshot($user, $course)['certificate_completion_text']);
        $submission->forceFill([
            'reviewed_at' => now()->subHours(2),
            'review_status' => ProjectSubmission::STATUS_NEEDS_RESUBMISSION,
        ])->save();
        self::assertSame('', $this->snapshot($user, $course)['certificate_completion_text']);
    }

    public function test_graduation_only_award_keeps_the_passage_wording_off_and_freezes_the_portfolio_qr(): void
    {
        $user = $this->student();
        $user->forceFill(['portfolio_slug' => 'rokn-'.strtolower(Str::random(24))])->save();
        $course = $this->course('كورس بمشروع تخرج فقط');
        $this->earned($user, $course);
        $project = $this->project($course, true);
        $submission = $this->submission($user, $project);
        $submission->forceFill(['review_source' => 'admin_manual'])->save();
        $this->portfolioItem($user, true);
        $this->approve($user);

        $certificate = app(CertificateService::class)->generate($user->fresh(), $course, 'أحمد حسن علي', false);

        self::assertNotNull($certificate);
        self::assertTrue($certificate->hasCompleteCredentialSnapshot());
        self::assertSame('reviewed_project', $certificate->verification_level);
        self::assertSame('', $certificate->certificate_completion_text);
        self::assertSame([['project_id' => $project->id, 'submission_id' => $submission->id]], $certificate->certificate_project_evidence);
        self::assertSame(RoknPublicUrl::portfolio($user->portfolio_slug), $certificate->certificate_qr_snapshot['url']);
    }

    public function test_revocation_stops_the_course_from_advertising_a_ready_certificate_without_changing_access(): void
    {
        $user = $this->student();
        $course = $this->course();
        $this->project($course);
        $this->earned($user, $course);
        $certificate = app(CertificateService::class)->generate($user, $course, 'أحمد حسن علي', false);
        self::assertNotNull($certificate);
        $details = '/api/v1/courses/'.$course->id.'/details';
        $this->actingAs($user, 'api')->getJson($details)->assertOk()
            ->assertJsonPath('data.certificate_available', true);
        $certificate->update(['revoked_at' => now()]);

        $this->getJson($details)->assertOk()
            ->assertJsonPath('data.certificate_included', true)
            ->assertJsonPath('data.certificate_available', false)
            ->assertJsonPath('data.certificate_revoked', true);
        $this->postJson('/api/v1/certificates/'.$course->id.'/issue')->assertGone();
        self::assertTrue(CourseEnrollment::query()->where('user_id', $user->id)->firstOrFail()->isActive());
    }

    public function test_latest_attempt_at_completion_is_authoritative_but_later_attempts_do_not_rewrite_it(): void
    {
        $user = $this->student();
        $course = $this->course();
        $this->earned($user, $course);
        $project = $this->project($course);
        $this->submission($user, $project);
        $later = $this->submission($user, $project);
        $later->forceFill(['review_status' => ProjectSubmission::STATUS_PENDING])->save();
        self::assertSame('', $this->snapshot($user, $course)['certificate_completion_text']);
        $later->forceFill(['submitted_at' => now(), 'reviewed_at' => null])->save();
        self::assertSame('واجتاز مشروعاته', $this->snapshot($user, $course)['certificate_completion_text']);
    }

    public function test_archived_earned_graph_is_used_after_the_current_course_changes(): void
    {
        $user = $this->student();
        $current = $this->course('النسخة الجديدة', 2);
        $old = $this->course('النسخة المنجزة', 1);
        $this->archive($current, $old);
        $this->earned($user, $current, 1);
        $oldProject = $this->project($old);
        $this->submission($user, $oldProject);
        $this->project($current); // This newer, unpassed requirement is not the earned graph.
        self::assertSame('واجتاز مشروعاته', $this->snapshot($user, $current)['certificate_completion_text']);

        $differentUser = $this->student();
        $differentCurrent = $this->course('أضيفت مشروعات لاحقًا', 2);
        $oldTheory = $this->course('النسخة القديمة بلا مشروعات', 1);
        $this->archive($differentCurrent, $oldTheory);
        $this->earned($differentUser, $differentCurrent, 1);
        $this->submission($differentUser, $this->project($differentCurrent));
        self::assertSame('', $this->snapshot($differentUser, $differentCurrent)['certificate_completion_text']);
    }

    public function test_new_certificate_requires_three_arabic_name_parts_before_reserving_a_credential(): void
    {
        $user = $this->student();
        $course = $this->course();
        $this->earned($user, $course);
        $issuer = app(CertificateService::class);
        foreach (['أحمد حسن', 'أحمد   حسن    ', 'أحمد حسن ٣', 'أحمد حسن Ali'] as $invalid) {
            self::assertNull($issuer->generate($user, $course, $invalid, false));
        }
        self::assertSame(0, Certificate::query()->where('user_id', $user->id)->count());

        $credential = $issuer->generate($user, $course, ' مُحمّد   عبد الرحمن علي ', false);
        self::assertSame('مُحمّد عبد الرحمن علي', $credential?->holder_name);
    }

    public function test_course_activity_counts_passed_projects_and_rendered_certificates_once(): void
    {
        $user = $this->student();
        $course = $this->course();
        $other = $this->course('كورس آخر');
        $this->earned($user, $course);
        $this->submission($user, $this->project($course));
        $this->submission($user, $this->project($other));
        $certificate = app(CertificateService::class)->generate($user, $course, 'أحمد حسن علي', false);
        self::assertNotNull($certificate);
        $counts = fn () => collect(app(ProductAnalyticsService::class)->overview(
            $course->id,
            ReportPeriod::fromKey('all')
        )['activity'])->keyBy('event');
        self::assertSame(0, $counts()['certificate_issued']['total']);

        $certificate->update(['image_path' => 'certificates/rendered.png']);
        $activity = $counts();
        foreach (['project_submitted', 'project_passed', 'certificate_issued'] as $event) {
            self::assertSame(1, $activity[$event]['total'], $event);
            self::assertSame(1, $activity[$event]['unique_actors'], $event);
        }
    }

    public function test_course_withdrawn_during_issuance_returns_unavailable(): void
    {
        $this->withoutMiddleware([AppFrontNameSpace::class]);
        $user = $this->student();
        $course = $this->course();
        $this->earned($user, $course);
        $this->actingAs($user, 'api');
        $withdrawn = false;
        User::retrieved(function (User $locked) use ($user, $course, &$withdrawn): void {
            if (! $withdrawn && $locked->is($user)) {
                $withdrawn = true;
                Course::whereKey($course->id)->delete();
            }
        });

        $response = $this->postJson("/api/v1/certificates/{$course->id}/issue", ['holder_name' => 'أحمد حسن علي']);
        self::assertTrue($withdrawn, $response->getContent());
        $response->assertNotFound();
        self::assertSame(0, Certificate::where('course_id', $course->id)->count());
    }

    public function test_issuance_locks_the_learner_then_shares_the_course_without_upgrading_it(): void
    {
        $user = $this->student();
        $course = $this->course('كورس قفل الإصدار');
        $this->earned($user, $course);
        $certificate = null;
        $locks = $this->recordLocks(function () use ($user, $course, &$certificate): void {
            $certificate = app(CertificateService::class)->generate($user, $course, 'أحمد حسن علي', false);
        });

        self::assertNotNull($certificate);
        self::assertSame((int) $user->id, (int) $certificate->user_id);
        self::assertSame(['users:update', 'courses:shared'], array_slice($locks, 0, 2));
        self::assertNotContains('courses:update', $locks);
    }

    public function test_missing_earned_graph_and_watch_only_completion_never_gain_project_claims(): void
    {
        $user = $this->student();
        $course = $this->course('نسخة حالية', 2);
        $this->earned($user, $course, 1);
        $this->submission($user, $this->project($course));
        self::assertSame('', $this->snapshot($user, $course)['certificate_completion_text']);

        $watcher = $this->student();
        $watchCourse = $this->course();
        $this->earned($watcher, $watchCourse, 1, false);
        $this->submission($watcher, $this->project($watchCourse));
        $snapshot = $this->snapshot($watcher, $watchCourse);
        self::assertSame('', $snapshot['certificate_completion_text']);
        self::assertNull($snapshot['certificate_curriculum_revision']);
    }

    public function test_project_evidence_crosses_only_explicit_learner_continuity_mappings(): void
    {
        $user = $this->student();
        $current = $this->course('النسخة المنجزة', 2);
        $old = $this->course('النسخة السابقة', 1);
        $this->archive($current, $old);
        $currentProject = $this->project($current);
        $oldProject = $this->project($old);
        $this->earned($user, $current, 2);
        $this->submission($user, $oldProject);
        $revision = CourseAuthoringRevision::query()->where('canonical_course_id', $current->id)->firstOrFail();
        DB::table('course_authoring_revision_entities')->insert([
            'course_authoring_revision_id' => $revision->id,
            'entity_type' => Project::class,
            'source_entity_id' => $oldProject->id,
            'revision_entity_id' => $currentProject->id,
            'survives_publish' => true,
            'carries_learner_state' => true,
            'learner_root_entity_id' => $oldProject->id,
        ]);
        self::assertSame('واجتاز مشروعاته', $this->snapshot($user, $current)['certificate_completion_text']);
        DB::table('course_authoring_revision_entities')->where('course_authoring_revision_id', $revision->id)
            ->update(['carries_learner_state' => false]);
        self::assertSame('', $this->snapshot($user, $current)['certificate_completion_text']);
    }

    public function test_new_qr_uses_only_existing_nonempty_approved_public_work(): void
    {
        $user = $this->student();
        $user->forceFill(['portfolio_slug' => 'rokn-'.strtolower(Str::random(24))])->save();
        $service = app(CertificateQrDestinationService::class);
        $publicId = (string) Str::uuid();
        $this->approve($user);
        self::assertSame('certificate', $service->forIssuance($user->fresh(), $publicId, true)['type']);

        $this->portfolioItem($user, false);
        $this->approve($user);
        self::assertSame('certificate', $service->forIssuance($user->fresh(), $publicId, true)['type']);
        $publicWork = $this->portfolioItem($user, true);
        self::assertSame('certificate', $service->forIssuance($user->fresh(), $publicId, true)['type']);
        $this->approve($user);
        $destination = $service->forIssuance($user->fresh(), $publicId, true);
        self::assertSame('portfolio', $destination['type']);
        self::assertSame('أعمال الطالب', $destination['title']);
        $theory = $service->forIssuance($user->fresh(), $publicId, false);
        self::assertSame(RoknPublicUrl::certificate($publicId), $theory['url']);
        self::assertSame('التحقق من الشهادة', $theory['title']);
        self::assertSame(RoknPublicUrl::portfolio($user->portfolio_slug), $destination['url']);

        // An unreviewed change leaves the approved version live, so the QR stays.
        DB::table('portfolio_items')->where('id', $publicWork->id)->update(['title' => 'unreviewed change']);
        self::assertSame('portfolio', $service->forIssuance($user->fresh(), $publicId, true)['type']);
        $this->approve($user);
        $user->forceFill(['portfolio_sharing_suspended_at' => now()])->save();
        self::assertSame('certificate', $service->forIssuance($user->fresh(), $publicId, true)['type']);
    }

    public function test_new_snapshots_keep_empty_claims_and_qr_targets_immutable_on_recovery(): void
    {
        $user = $this->student();
        $course = $this->course();
        $publicId = (string) Str::uuid();
        $snapshot = app(CertificateIssuanceSnapshotService::class)->forIssuance($user, $course, $publicId);
        $certificate = $this->credential($user, $course, $publicId, $snapshot);
        $destination = $snapshot['certificate_qr_snapshot'];
        $certificate->forceFill([
            'certificate_design_version' => 'different',
            'certificate_completion_text' => CertificateTextTemplateService::PROJECTS_COMPLETION,
            'certificate_curriculum_revision' => 99,
            'certificate_project_evidence' => [['project_id' => 1, 'submission_id' => 1]],
            'certificate_qr_snapshot' => ['type' => 'portfolio', 'url' => 'https://other.test', 'title' => 'changed', 'hint' => 'changed'],
        ])->save();
        $certificate = $certificate->fresh();
        self::assertSame('editorial_v3', $certificate->certificate_design_version);
        self::assertSame('', $certificate->certificate_completion_text);
        self::assertNull($certificate->certificate_curriculum_revision);
        self::assertSame([], $certificate->certificate_project_evidence);
        self::assertSame($destination, $certificate->certificate_qr_snapshot);
        self::assertSame($destination, app(CertificateQrDestinationService::class)->for($certificate));
        self::assertSame('pending', $certificate->image_path);
    }

    public function test_portfolio_qr_does_not_switch_after_moderation_or_slug_changes(): void
    {
        $user = $this->student();
        $course = $this->course();
        $user->forceFill(['portfolio_slug' => 'rokn-'.strtolower(Str::random(24))])->save();
        $this->portfolioItem($user, true);
        $this->approve($user);
        $this->earned($user, $course);
        $this->submission($user, $this->project($course));
        $publicId = (string) Str::uuid();
        $snapshot = app(CertificateIssuanceSnapshotService::class)->forIssuance($user->fresh(), $course, $publicId);
        $certificate = $this->credential($user, $course, $publicId, $snapshot);
        self::assertSame('portfolio', $snapshot['certificate_qr_snapshot']['type']);
        $user->forceFill([
            'portfolio_slug' => 'rokn-'.strtolower(Str::random(24)),
            'portfolio_sharing_status' => 'rejected',
            'portfolio_sharing_suspended_at' => now(),
        ])->save();
        self::assertSame($snapshot['certificate_qr_snapshot'], app(CertificateQrDestinationService::class)->for($certificate->fresh()));
    }

    public function test_incomplete_prelaunch_credentials_are_rejected_without_inventing_a_snapshot(): void
    {
        $user = $this->student();
        $course = $this->course();
        $user->forceFill(['portfolio_slug' => 'rokn-'.strtolower(Str::random(24))])->save();
        $legacy = $this->credential($user, $course, (string) Str::uuid(), [
            'certificate_text_template_key' => 'skills',
            'certificate_text' => 'تقديرًا لإتمام التدريب العملي في كورس',
        ]);
        $oldDestination = app(CertificateQrDestinationService::class)->for($legacy);
        self::assertNull($oldDestination);
        self::assertFalse($legacy->hasCompleteCredentialSnapshot());
        $legacy->forceFill([
            'certificate_text' => 'أتم كورس',
            'certificate_design_version' => 'editorial_v3',
            'certificate_qr_snapshot' => ['type' => 'certificate'],
            'certificate_completion_text' => 'واجتاز مشروعاته',
        ])->save();
        self::assertNull($legacy->fresh()->certificate_design_version);
        self::assertNull($legacy->fresh()->certificate_qr_snapshot);
        self::assertNull($legacy->fresh()->certificate_completion_text);
        self::assertSame('تقديرًا لإتمام التدريب العملي في كورس', $legacy->fresh()->certificate_text);
        self::assertSame($oldDestination, app(CertificateQrDestinationService::class)->for($legacy->fresh()));
    }

    public function test_retired_designs_are_unavailable_without_rewriting_or_queuing_the_credential(): void
    {
        $this->withoutMiddleware([AppFrontNameSpace::class]);
        Queue::fake();
        $user = $this->student();
        $course = $this->course();
        $publicId = (string) Str::uuid();
        $certificate = $this->credential($user, $course, $publicId, [
            ...CertificateSnapshot::attributes($publicId),
            'certificate_text_template_key' => 'completion',
        ]);
        $this->actingAs($user, 'api');
        foreach ([null, 'editorial_v1', 'editorial_v2'] as $version) {
            DB::table('certificates')->where('id', $certificate->id)
                ->update(['certificate_design_version' => $version]);
            $before = $certificate->fresh()->getAttributes();
            $this->getJson('/api/v1/certificates')->assertOk()
                ->assertJsonPath('data', [])
                ->assertJsonPath('unavailable_course_ids', [(int) $course->id]);
            $this->getJson("/api/v1/certificates/{$course->id}")->assertConflict()
                ->assertJsonPath('code', 'certificate_snapshot_invalid');
            $this->postJson("/api/v1/certificates/{$course->id}/issue")->assertConflict()
                ->assertJsonPath('code', 'certificate_snapshot_invalid');
            $this->get('/c/'.$publicId)->assertNotFound();
            self::assertNull(app(CertificateService::class)->generate($user, $course));
            self::assertSame($before, $certificate->fresh()->getAttributes());
        }
        Queue::assertNothingPushed();
    }

    public function test_new_credential_with_missing_qr_snapshot_does_not_invent_a_target_on_recovery(): void
    {
        $certificate = new Certificate;
        $certificate->forceFill([
            'public_id' => (string) Str::uuid(),
            'certificate_design_version' => 'editorial_v3',
            'certificate_text_template_key' => 'skills',
            'certificate_qr_snapshot' => null,
        ]);
        self::assertNull(app(CertificateQrDestinationService::class)->for($certificate));
    }

    public function test_api_and_public_verification_show_only_the_issued_completion_snapshot(): void
    {
        $this->withoutMiddleware([AppFrontNameSpace::class]);
        $user = $this->student();
        $course = $this->course('كورس الشهادة المصدرة');
        $this->earned($user, $course);
        $this->submission($user, $this->project($course));
        $publicId = (string) Str::uuid();
        $snapshot = app(CertificateIssuanceSnapshotService::class)->forIssuance($user, $course, $publicId);
        $certificate = $this->credential($user, $course, $publicId, $snapshot);
        $payload = (new CertificateResource($certificate))->resolve();
        self::assertSame('أتم كورس', $payload['certificate_text']);
        self::assertSame('واجتاز مشروعاته', $payload['certificate_completion_text']);
        self::assertSame('editorial_v3', $payload['certificate_design_version']);
        $course->forceFill(['name_ar' => 'اسم لاحق', 'certificate_text_template_key' => 'knowledge'])->save();
        $this->get('/c/'.$publicId)->assertOk()
            ->assertSee('أتم كورس')->assertSee('واجتاز مشروعاته')
            ->assertSee('كورس الشهادة المصدرة')->assertDontSee('اسم لاحق');

        $other = $this->student();
        $withoutProjects = $this->course('كورس بلا مشروعات');
        $otherId = (string) Str::uuid();
        $plainSnapshot = app(CertificateIssuanceSnapshotService::class)->forIssuance($other, $withoutProjects, $otherId);
        $plain = $this->credential($other, $withoutProjects, $otherId, $plainSnapshot);
        self::assertSame('', (new CertificateResource($plain))->resolve()['certificate_completion_text']);
        $this->get('/c/'.$otherId)->assertOk()->assertSee('أتم كورس')->assertDontSee('واجتاز مشروعاته');
    }

    public function test_incomplete_or_inconsistent_new_snapshots_are_not_complete_credentials(): void
    {
        $user = $this->student();
        $course = $this->course();
        $publicId = (string) Str::uuid();
        $snapshot = app(CertificateIssuanceSnapshotService::class)->forIssuance($user, $course, $publicId);
        $certificate = $this->credential($user, $course, $publicId, $snapshot);
        self::assertTrue($certificate->hasCompleteCredentialSnapshot());
        $validQr = $snapshot['certificate_qr_snapshot'];
        $invalidStates = [
            ['certificate_design_version' => 'unknown'],
            ['certificate_design_version' => null],
            ['certificate_design_version' => 'editorial_v1'],
            ['certificate_design_version' => 'editorial_v2'],
            ['certificate_text' => 'Unapproved wording'],
            ['certificate_completion_text' => null],
            ['certificate_completion_text' => 'Undocumented claim'],
            ['certificate_project_evidence' => null],
            ['certificate_project_evidence' => [['project_id' => 1, 'submission_id' => 2]]],
            ['certificate_curriculum_revision' => 0],
            ['certificate_completion_text' => 'واجتاز مشروعاته'],
            ['certificate_completion_text' => 'واجتاز مشروعاته', 'certificate_curriculum_revision' => 1],
            ['certificate_qr_snapshot' => null],
            ['certificate_qr_snapshot' => array_diff_key($validQr, ['hint' => true])],
            ['certificate_qr_snapshot' => array_replace($validQr, ['title' => ''])],
            ['certificate_qr_snapshot' => array_replace($validQr, ['type' => 'external'])],
            ['certificate_qr_snapshot' => array_replace($validQr, ['url' => 'https://rokn.app/c/'.Str::uuid()])],
            ['certificate_qr_snapshot' => array_replace($validQr, ['url' => 'javascript:alert(1)'])],
        ];
        foreach ($invalidStates as $attributes) {
            $invalid = clone $certificate;
            $invalid->forceFill($attributes);
            self::assertFalse($invalid->hasCompleteCredentialSnapshot(), json_encode($attributes));
            self::assertNull(app(CertificateQrDestinationService::class)->for($invalid));
        }

        $claimed = clone $certificate;
        $claimed->forceFill([
            'certificate_completion_text' => 'واجتاز مشروعاته',
            'certificate_curriculum_revision' => 1,
            'certificate_project_evidence' => [['project_id' => 1, 'submission_id' => 2]],
        ]);
        self::assertTrue($claimed->hasCompleteCredentialSnapshot());
        $claimed->certificate_project_evidence = [
            ['project_id' => 1, 'submission_id' => 2],
            ['project_id' => 1, 'submission_id' => 3],
        ];
        self::assertFalse($claimed->hasCompleteCredentialSnapshot());
    }

    private function student(): User
    {
        return User::query()->forceCreate([
            'name' => 'طالب ركن', 'email' => Str::uuid().'@rokn.test',
            'role' => 'client', 'active' => true,
        ]);
    }

    private function course(string $name = 'كورس الاختبار', int $revision = 1): Course
    {
        return Course::query()->forceCreate([
            'tenant_id' => 1, 'name_ar' => $name, 'price' => 0,
            'certificate_text_template_key' => 'completion',
            'is_coming_soon' => false, 'is_catalog_visible' => true,
            'authoring_version' => $revision, 'last_published_authoring_version' => $revision,
            'published_at' => now()->subDays(2),
        ]);
    }

    private function earned(User $user, Course $course, int $revision = 1, bool $withProjects = true): void
    {
        CourseEnrollment::query()->forceCreate([
            'tenant_id' => 1, 'user_id' => $user->id, 'course_id' => $course->id,
            'enrolled_at' => now()->subDays(2), 'is_active' => true,
            'completed_curriculum_revision' => $revision,
            'curriculum_completed_at' => now()->subHour(),
            'completed_with_projects' => $withProjects,
        ]);
    }

    private function project(Course $course, bool $graduation = false): Project
    {
        $module = CourseModule::query()->firstOrCreate(
            ['course_id' => $course->id], ['title_ar' => 'الوحدة', 'order' => 1]
        );
        $project = Project::query()->create([
            'requirements_text_ar' => 'نفّذ المشروع', 'is_graduation_project' => $graduation,
        ]);
        CourseSection::query()->create([
            'course_id' => $course->id, 'module_id' => $module->id,
            'section_type' => 'project', 'sectionable_type' => Project::class,
            'sectionable_id' => $project->id, 'title_ar' => 'المشروع', 'order' => $project->id,
        ]);

        return $project;
    }

    private function submission(User $user, Project $project): ProjectSubmission
    {
        return ProjectSubmission::query()->create([
            'public_id' => (string) Str::uuid(), 'user_id' => $user->id, 'project_id' => $project->id,
            'idempotency_key' => (string) Str::uuid(),
            'review_status' => ProjectSubmission::STATUS_PASSED,
            'submitted_at' => now()->subHours(3), 'reviewed_at' => now()->subHours(2),
        ]);
    }

    private function archive(Course $current, Course $old): void
    {
        CourseAuthoringRevision::query()->create([
            'canonical_course_id' => $current->id, 'revision_course_id' => $old->id,
            'base_authoring_version' => 1, 'published_authoring_version' => 2,
            'status' => CourseAuthoringRevision::ARCHIVED,
            'clone_key' => (string) Str::uuid(), 'published_at' => now()->subMinutes(30),
        ]);
    }

    private function portfolioItem(User $user, bool $public): PortfolioItem
    {
        $item = PortfolioItem::query()->create([
            'user_id' => $user->id, 'title' => 'أعمالي', 'is_public' => $public,
        ]);
        PortfolioMedia::query()->create([
            'portfolio_item_id' => $item->id, 'file_path' => 'portfolio/example.jpg', 'file_type' => 'image',
            'content_sha256' => str_repeat('a', 64),
        ]);

        return $item;
    }

    /** The dashboard's approval: it stores the publication the public page serves. */
    private function approve(User $user): void
    {
        $fresh = $user->fresh();
        $snapshot = app(PortfolioReviewReadService::class)->snapshot($fresh);
        $this->mock(BunnyDeliveryService::class)->shouldReceive('storageUrl')
            ->andReturn('https://cdn.rokn.test/ready.jpg');
        foreach ($fresh->portfolioItems()->shareable()->pluck('id') as $id) {
            app(PortfolioMediaMutationService::class)->finalize($fresh, $id, true);
        }
        $this->app->forgetInstance(BunnyDeliveryService::class);
    }

    private function snapshot(User $user, Course $course): array
    {
        return app(CertificateIssuanceSnapshotService::class)
            ->forIssuance($user->fresh(), $course->fresh(), (string) Str::uuid());
    }

    private function credential(User $user, Course $course, string $publicId, array $snapshot): Certificate
    {
        return Certificate::query()->create(array_merge([
            'public_id' => $publicId, 'user_id' => $user->id, 'course_id' => $course->id,
            'holder_name' => 'طالب ركن', 'course_name' => $course->name_ar,
            'generated_at' => now(), 'image_path' => 'pending', 'status' => 'active',
            'verification_level' => 'completion',
        ], $snapshot));
    }
}
