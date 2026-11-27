<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\GenerateProjectFeedback;
use App\Models\Course;
use App\Models\CourseEnrollment;
use App\Models\Project;
use App\Models\ProjectSubmission;
use App\Models\User;
use App\Services\CourseEntitlementService;
use App\Services\ProjectSubmissionEffortGuard;
use App\Services\ProjectSubmissionEvaluationScheduler;
use App\Services\ProjectSubmissionReviewService;
use App\Services\ProjectSubmissionService;
use App\Support\ProjectSubmissionEvaluationSnapshot;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Mpdf\Mpdf;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LearningPlatformTestCase;

final class ProjectSubmissionReviewTest extends LearningPlatformTestCase
{
    public function test_project_pending_is_authoritative_and_idempotency_cannot_change_content(): void
    {
        $user = $this->user();
        $projectId = DB::table('projects')->insertGetId([
            'requirements_text' => 'نفذ المشروع',
            'passing_score' => 50,
            'fallback_review_delay_seconds' => 30,
            'is_graduation_project' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $project = Project::query()->findOrFail($projectId);
        $this->grantProjectAccess($user, $project);
        $service = app(ProjectSubmissionService::class);

        $submission = $service->submit(
            $user,
            $project,
            'هذه محاولة حقيقية قابلة للمراجعة',
            null,
            'project-test-key'
        );
        $replay = $service->submit(
            $user,
            $project,
            'هذه محاولة حقيقية قابلة للمراجعة',
            null,
            'project-test-key'
        );

        self::assertSame(ProjectSubmission::STATUS_PENDING, $submission->review_status);
        self::assertSame($submission->id, $replay->id);
        $this->assertDatabaseMissing('user_project_evaluations', [
            'user_id' => $user->id,
            'project_id' => $project->id,
        ]);

        $this->expectException(\UnexpectedValueException::class);
        $service->submit(
            $user,
            $project,
            'محتوى مختلف بنفس المفتاح',
            null,
            'project-test-key'
        );
    }

    public function test_project_submission_freezes_published_requirements_without_legacy_ai_controls(): void
    {
        $user = $this->user();
        $project = Project::query()->create([
            'requirements_text' => 'نفذ النسخة الأصلية',
            'ai_prompt' => 'قيّم المتطلبات الأصلية فقط',
            'ai_model_type' => 'openai/original-model',
            'temperature' => .2,
            'tokens_number' => 240,
            'passing_score' => 65,
            'fallback_review_delay_seconds' => 30,
            'is_graduation_project' => false,
        ]);
        $this->grantProjectAccess($user, $project);
        $submission = app(ProjectSubmissionService::class)->submit(
            $user,
            $project,
            'هذه محاولة حقيقية مرتبطة بالمتطلبات الأصلية',
            null,
            'frozen-project-review-policy'
        );

        $project->forceFill([
            'requirements_text' => 'متطلبات جديدة لا تخص هذه المحاولة',
            'ai_prompt' => 'تعليمات جديدة',
            'ai_model_type' => 'openai/new-model',
            'temperature' => .9,
            'tokens_number' => 900,
            'passing_score' => 90,
        ])->save();

        $snapshot = ProjectSubmissionEvaluationSnapshot::fromSubmission($submission->fresh());
        self::assertNotNull($snapshot);
        self::assertSame('نفذ النسخة الأصلية', data_get($snapshot, 'project.requirements_text'));
        self::assertArrayNotHasKey('ai_prompt', $snapshot['project']);
        self::assertArrayNotHasKey('ai_model_type', $snapshot['project']);
        self::assertArrayNotHasKey('tokens_number', $snapshot['project']);
        self::assertArrayNotHasKey('passing_score', $snapshot['project']);

        $legacySnapshot = ProjectSubmissionEvaluationSnapshot::capture(
            $project,
            null,
            null,
            null
        );
        $legacySnapshot['version'] = 1;
        $legacySnapshot['project']['ai_prompt'] = 'تعليمات قديمة';
        $legacySnapshot['project']['temperature'] = .2;
        $legacySnapshot['project']['tokens_number'] = 240;
        $legacySnapshot['project']['passing_score'] = 65;
        unset(
            $legacySnapshot['course'],
            $legacySnapshot['project']['title'],
            $legacySnapshot['project']['title_ar'],
            $legacySnapshot['project']['title_en'],
            $legacySnapshot['fingerprint']
        );
        $legacySnapshot['fingerprint'] = hash('sha256', json_encode(
            $legacySnapshot,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        ));
        $submission->forceFill(['evaluation_snapshot' => $legacySnapshot]);
        self::assertNull(ProjectSubmissionEvaluationSnapshot::fromSubmission($submission));
    }

    public function test_project_submission_service_rechecks_course_access_inside_its_transaction(): void
    {
        $user = $this->user();
        $course = $this->course();
        $project = Project::query()->create([
            'requirements_text' => 'مشروع داخل كورس لا يملكه الطالب',
            'passing_score' => 50,
            'fallback_review_delay_seconds' => 30,
            'is_graduation_project' => false,
        ]);
        DB::table('course_sections')->insert([
            'course_id' => $course->id,
            'sectionable_type' => Project::class,
            'sectionable_id' => $project->id,
            'section_type' => 'project',
            'title_ar' => 'مشروع محمي',
            'order' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        try {
            app(ProjectSubmissionService::class)->submit(
                $user,
                $project,
                'محاولة لا ينبغي قبولها بلا فئة نشطة',
                null,
                'missing-course-entitlement'
            );
            self::fail('The service accepted a course project without an active enrollment.');
        } catch (AuthorizationException) {
            self::assertSame(0, ProjectSubmission::query()->count());
        }
    }

    public function test_effort_guard_writes_the_only_project_result(): void
    {
        $user = $this->user();
        $project = Project::query()->create([
            'requirements_text' => 'نفذ المشروع',
            'passing_score' => 50,
            'fallback_review_delay_seconds' => 30,
            'is_graduation_project' => false,
        ]);
        $this->grantProjectAccess($user, $project);
        $submission = app(ProjectSubmissionService::class)->submit(
            $user,
            $project,
            'قصير',
            null,
            'effort-guard-audit'
        );
        self::assertSame(ProjectSubmission::STATUS_NEEDS_RESUBMISSION, $submission->review_status);
        self::assertSame('effort_guard', $submission->review_source);
        self::assertSame(0, $submission->score);
        self::assertNotSame('', trim((string) $submission->feedback));
        self::assertNotNull($submission->reviewed_at);
    }

    public function test_submission_copies_the_access_plan_receipt_instead_of_following_later_changes(): void
    {
        $user = $this->user();
        $course = $this->course();
        $plan = $this->paidPlanTerms($course);
        $enrollment = CourseEnrollment::query()->create([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'access_plan_id' => $plan['id'],
            'access_plan_snapshot' => $plan['snapshot'],
            'is_active' => true,
            'enrolled_at' => now(),
        ]);
        $project = Project::query()->create([
            'requirements_text' => 'مشروع له فئة ثابتة وقت التسليم',
            'passing_score' => 50,
            'fallback_review_delay_seconds' => 30,
            'is_graduation_project' => false,
        ]);
        $sectionId = DB::table('course_sections')->insertGetId([
            'course_id' => $course->id,
            'sectionable_type' => Project::class,
            'sectionable_id' => $project->id,
            'section_type' => 'project',
            'title_ar' => 'مشروع التطبيق',
            'order' => 2,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $submission = app(ProjectSubmissionService::class)->submit(
            $user,
            $project,
            'تسليم واضح تحت الفئة التي اشتريتها',
            null,
            'frozen-access-plan-review-policy'
        );
        $changedTerms = $plan['snapshot'];
        $changedTerms['name_ar'] = 'اسم لاحق لا يخص التسليم';
        $enrollment->forceFill(['access_plan_snapshot' => $changedTerms])->save();

        $snapshot = ProjectSubmissionEvaluationSnapshot::fromSubmission($submission->fresh());
        self::assertNotNull($snapshot);
        self::assertSame($course->id, data_get($snapshot, 'course_id'));
        self::assertSame($sectionId, data_get($snapshot, 'section_id'));
        self::assertSame($course->name_ar, data_get($snapshot, 'course.title_ar'));
        self::assertSame('مشروع التطبيق', data_get($snapshot, 'project.title_ar'));
        self::assertSame($enrollment->id, data_get($snapshot, 'access.enrollment_id'));
        self::assertSame($plan['id'], data_get($snapshot, 'access.access_plan_id'));
        self::assertSame(
            $plan['snapshot']['name_ar'],
            data_get($snapshot, 'access.terms.name_ar')
        );
    }

    public function test_captured_project_entitlement_survives_drafting_the_next_course_revision(): void
    {
        $user = $this->user();
        $course = $this->course();
        $plan = $this->paidPlanTerms($course);
        $enrollment = CourseEnrollment::query()->create([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'access_plan_id' => $plan['id'],
            'access_plan_snapshot' => $plan['snapshot'],
            'is_active' => true,
            'enrolled_at' => now(),
        ]);

        // Authoring state controls discovery and new admissions. It must not
        // erase an active paid contract captured by an accepted submission.
        $course->forceFill(['is_coming_soon' => true])->save();
        $access = app(CourseEntitlementService::class);

        self::assertNull($access->activeEnrollmentFor($user->id, $course->id));
        self::assertSame(
            $enrollment->id,
            $access->activeCapturedEnrollmentFor(
                $user->id,
                $course->id,
                $enrollment->id
            )?->id
        );

        $enrollment->forceFill(['is_active' => false])->save();
        self::assertNull($access->activeCapturedEnrollmentFor(
            $user->id,
            $course->id,
            $enrollment->id
        ));
    }

    public function test_admin_can_pass_project_submission_on_its_canonical_row(): void
    {
        $student = $this->user();
        $admin = $this->user(['role' => 'admin']);
        $projectId = DB::table('projects')->insertGetId([
            'requirements_text' => 'نفذ المشروع',
            'passing_score' => 50,
            'fallback_review_delay_seconds' => 300,
            'is_graduation_project' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $project = Project::query()->findOrFail($projectId);
        $this->grantProjectAccess($student, $project);
        $submission = app(ProjectSubmissionService::class)->submit(
            $student,
            $project,
            'هذه محاولة تنتظر قرار المراجع الإداري',
            null,
            'admin-project-pass'
        );

        $this->actingAs($admin)
            ->post(route('admin.project-submissions.pass', $submission), [
                'feedback' => 'تنفيذ واضح ومستوفٍ للمتطلبات.',
            ])
            ->assertRedirect(route('admin.project-submissions.show', $submission));

        $submission->refresh();
        self::assertSame(ProjectSubmission::STATUS_PASSED, $submission->review_status);
        self::assertSame('admin_manual', $submission->review_source);
        self::assertSame(100, $submission->score);
        self::assertSame($admin->id, $submission->reviewed_by);
        self::assertNotNull($submission->reviewed_at);
        self::assertSame('تنفيذ واضح ومستوفٍ للمتطلبات.', $submission->feedback);
        self::assertTrue((bool) data_get($submission->submission_metadata, 'skill_verified'));
        $this->assertDatabaseMissing('user_project_evaluations', [
            'user_id' => $student->id,
            'project_id' => $project->id,
        ]);
    }

    public function test_review_recovery_deadline_does_not_grant_progress_before_a_decision(): void
    {
        Bus::fake();
        $student = $this->user();
        $admin = $this->user(['role' => 'admin']);
        $projectId = DB::table('projects')->insertGetId([
            'requirements_text' => 'نفذ المشروع',
            'passing_score' => 50,
            'fallback_review_delay_seconds' => 30,
            'is_graduation_project' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $project = Project::query()->findOrFail($projectId);
        $this->grantProjectAccess($student, $project);
        $service = app(ProjectSubmissionService::class);
        $submission = $service->submit(
            $student,
            $project,
            'محاولة واضحة بذل فيها الطالب مجهودًا حقيقيًا',
            null,
            'graceful-participation-test'
        );
        $submission->forceFill(['auto_pass_at' => now()->subSecond()])->save();

        $submission = app(ProjectSubmissionEvaluationScheduler::class)->dispatchIfDue($submission->fresh());

        self::assertSame(ProjectSubmission::STATUS_PENDING, $submission->review_status);
        self::assertNull($submission->review_source);
        self::assertNull($submission->score);
        self::assertSame('queued', data_get($submission->submission_metadata, 'evaluation.status'));
        self::assertFalse((bool) data_get($submission->submission_metadata, 'skill_verified'));
        self::assertNull(data_get($submission->submission_metadata, 'ai_feedback'));
        Bus::assertNotDispatched(GenerateProjectFeedback::class);
        $this->assertDatabaseMissing('user_project_evaluations', [
            'user_id' => $student->id,
            'project_id' => $project->id,
        ]);

        $submission = app(ProjectSubmissionReviewService::class)->reviewByStaff(
            $submission,
            $admin,
            true,
            'راجعها الفريق واعتمد جودة التنفيذ.'
        );
        self::assertSame('admin_manual', $submission->review_source);
        self::assertSame(100, $submission->score);
        self::assertTrue((bool) data_get($submission->submission_metadata, 'skill_verified'));
        self::assertSame('راجعها الفريق واعتمد جودة التنفيذ.', $submission->feedback);
    }

    public function test_admin_can_reject_pending_project_but_cannot_overwrite_final_decision(): void
    {
        $student = $this->user();
        $admin = $this->user(['role' => 'admin']);
        $projectId = DB::table('projects')->insertGetId([
            'requirements_text' => 'نفذ المشروع',
            'passing_score' => 50,
            'fallback_review_delay_seconds' => 300,
            'is_graduation_project' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $project = Project::query()->findOrFail($projectId);
        $this->grantProjectAccess($student, $project);
        $service = app(ProjectSubmissionService::class);
        $submission = $service->submit(
            $student,
            $project,
            'هذه محاولة تحتاج إلى توضيح بعض الخطوات',
            null,
            'admin-project-reject'
        );

        $this->actingAs($admin)
            ->post(route('admin.project-submissions.reject', $submission), [
                'feedback' => 'أرفق صورة النتيجة واشرح الخطوة الأخيرة.',
            ])
            ->assertRedirect(route('admin.project-submissions.show', $submission));

        $submission->refresh();
        self::assertSame(ProjectSubmission::STATUS_NEEDS_RESUBMISSION, $submission->review_status);
        self::assertSame(0, $submission->score);
        self::assertSame($admin->id, $submission->reviewed_by);

        $this->expectException(ValidationException::class);
        app(ProjectSubmissionReviewService::class)->reviewByStaff($submission, $admin, true, 'محاولة تغيير القرار');
    }

    public function test_project_review_service_rejects_non_staff_reviewer(): void
    {
        $student = $this->user();
        $projectId = DB::table('projects')->insertGetId([
            'requirements_text' => 'نفذ المشروع',
            'passing_score' => 50,
            'fallback_review_delay_seconds' => 300,
            'is_graduation_project' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $project = Project::query()->findOrFail($projectId);
        $this->grantProjectAccess($student, $project);
        $service = app(ProjectSubmissionService::class);
        $submission = $service->submit(
            $student,
            $project,
            'محاولة لا يحق للطالب مراجعتها بنفسه',
            null,
            'non-admin-project-review'
        );

        try {
            app(ProjectSubmissionReviewService::class)->reviewByStaff($submission, $student, true);
            self::fail('A client was allowed to review a project submission.');
        } catch (AuthorizationException $exception) {
            self::assertSame(ProjectSubmission::STATUS_PENDING, $submission->fresh()->review_status);
        }
    }

    public function test_project_effort_guard_rejects_empty_documents_without_grading_real_work(): void
    {
        $guard = app(ProjectSubmissionEffortGuard::class);

        $emptyText = UploadedFile::fake()->createWithContent(
            'empty.txt',
            str_repeat(" \n", 300)
        );
        self::assertSame(
            ProjectSubmission::EFFORT_INVALID,
            $guard->assess(null, [$emptyText])
        );

        $brokenPdf = UploadedFile::fake()->createWithContent(
            'broken.pdf',
            "%PDF-1.7\n".str_repeat('x', 700)."\n%%EOF"
        );
        self::assertSame(
            ProjectSubmission::EFFORT_INVALID,
            $guard->assess(null, [$brokenPdf])
        );

        $writer = new Mpdf(['tempDir' => sys_get_temp_dir()]);
        $writer->WriteHTML('<h1>Project evidence</h1><p>A completed piece of work.</p>');
        $validPdfBody = $writer->Output('', 'S');

        // PDF whitespace is interchangeable. Keep every byte offset intact
        // while producing a valid document that the former literal check
        // (`/Type /Page`) rejected.
        $validPdfBody = str_replace('/Type /Page', "/Type\t/Page", $validPdfBody);
        self::assertStringNotContainsString('/Type /Page', substr($validPdfBody, 0, 262144));

        $compactValidPdf = UploadedFile::fake()->createWithContent(
            'valid-project.pdf',
            $validPdfBody
        );
        $reader = new Mpdf(['tempDir' => sys_get_temp_dir()]);
        self::assertSame(1, $reader->SetSourceFile($compactValidPdf->getRealPath()));
        self::assertSame(
            ProjectSubmission::EFFORT_VALID,
            $guard->assess(null, [$compactValidPdf])
        );

        $realNote = UploadedFile::fake()->createWithContent(
            'work.txt',
            str_repeat('شرحت ما نفذته في المشروع والنتيجة التي وصلت إليها ', 20)
        );
        self::assertSame(
            ProjectSubmission::EFFORT_VALID,
            $guard->assess(null, [$realNote])
        );
    }

    #[DataProvider('projectImageContentCases')]
    public function test_project_image_submission_judges_visible_colours_not_png_encoding(
        bool $palette,
        array $background,
        array $foreground,
        bool $hasContent
    ): void {
        self::assertTrue(function_exists('imagecreatefromstring'), 'Project image acceptance requires GD.');
        Storage::fake('local');
        $student = $this->user();
        $project = Project::query()->create([
            'requirements_text' => 'ارفع التصميم الذي نفذته',
            'fallback_review_delay_seconds' => 30,
            'is_graduation_project' => false,
        ]);
        $this->grantProjectAccess($student, $project);

        $image = $palette ? imagecreate(160, 160) : imagecreatetruecolor(160, 160);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        $paper = imagecolorallocatealpha($image, ...array_pad($background, 4, 0));
        $ink = imagecolorallocatealpha($image, ...array_pad($foreground, 4, 0));
        imagefill($image, 0, 0, $paper);
        imagefilledrectangle($image, 24, 24, 135, 72, $ink);
        imagefilledellipse($image, 80, 112, 70, 48, $ink);
        ob_start();
        imagepng($image, null, 0);
        $bytes = (string) ob_get_clean();
        imagedestroy($image);
        $file = UploadedFile::fake()->createWithContent('project.png', $bytes);
        self::assertGreaterThan(512, $file->getSize());

        $submission = app(ProjectSubmissionService::class)->submit(
            $student, $project, null, [$file], 'image-content-check'
        );

        self::assertSame(
            $hasContent ? ProjectSubmission::EFFORT_VALID : ProjectSubmission::EFFORT_INVALID,
            $submission->effort_status
        );
        self::assertSame(
            $hasContent ? ProjectSubmission::STATUS_PENDING : ProjectSubmission::STATUS_NEEDS_RESUBMISSION,
            $submission->review_status
        );
    }

    public static function projectImageContentCases(): array
    {
        return [
            'indexed PNG artwork' => [true, [250, 250, 250], [0, 80, 180], true],
            'truecolor artwork' => [false, [250, 250, 250], [0, 80, 180], true],
            'different hues with the same mean brightness' => [false, [240, 0, 0], [0, 0, 240], true],
            'indexed black logo on transparent background' => [true, [0, 0, 0, 127], [0, 0, 0, 0], true],
            'white logo on transparent background' => [false, [255, 255, 255, 127], [255, 255, 255, 0], true],
            'invisible colours are not visible work' => [false, [240, 0, 0, 127], [0, 0, 240, 127], false],
            'near-transparent colours are not visible work' => [false, [240, 0, 0, 126], [0, 0, 240, 126], false],
            'near-transparent mask is not visible work' => [false, [240, 0, 0, 127], [0, 0, 240, 126], false],
            'visibly translucent artwork remains valid' => [false, [240, 0, 0, 127], [0, 0, 240, 110], true],
            'uniform dark PNG' => [true, [0, 0, 0], [0, 0, 0], false],
            'uniform white PNG' => [false, [255, 255, 255], [255, 255, 255], false],
            'uniform coloured PNG' => [false, [0, 120, 220], [0, 120, 220], false],
        ];
    }

    public function test_admin_downloads_project_file_from_private_submission_path(): void
    {
        Storage::fake('local');
        $student = $this->user();
        $admin = $this->user(['role' => 'admin']);
        $projectId = DB::table('projects')->insertGetId([
            'requirements_text' => 'نفذ المشروع',
            'passing_score' => 50,
            'fallback_review_delay_seconds' => 300,
            'is_graduation_project' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $project = Project::query()->findOrFail($projectId);
        $this->grantProjectAccess($student, $project);
        $submission = app(ProjectSubmissionService::class)->submit(
            $student,
            $project,
            'المحاولة لها ملف خاص لا يعرض من public storage',
            null,
            'admin-project-download'
        );
        $path = "project_submissions/{$student->id}/{$project->id}/stored-file.pdf";
        Storage::disk('local')->put($path, 'private project payload');
        $submission->update([
            'submission_file' => $path,
            'original_file_name' => '../../answer.pdf',
            'mime_type' => 'application/pdf',
            'file_size' => 23,
        ]);

        $this->actingAs($admin)
            ->get(route('admin.project-submissions.download', $submission))
            ->assertOk()
            ->assertDownload('rokn-file.pdf');

        $submission->update(['submission_file' => '../outside-project-submissions.txt']);
        $this->actingAs($admin)
            ->get(route('admin.project-submissions.download', $submission))
            ->assertNotFound();
    }

    public function test_project_submission_keeps_and_reads_the_exact_shared_disk_used_at_upload(): void
    {
        $sharedRoot = sys_get_temp_dir().DIRECTORY_SEPARATOR
            .'rokn-project-test-'.bin2hex(random_bytes(6));
        config()->set('filesystems.disks.project-shared', [
            'driver' => 'local',
            'root' => $sharedRoot,
            'throw' => false,
        ]);
        app('filesystem')->forgetDisk('project-shared');
        config()->set('projects.submission_disk', 'project-shared');

        $student = $this->user();
        $admin = $this->user(['role' => 'admin']);
        $projectId = DB::table('projects')->insertGetId([
            'requirements_text' => 'نفذ المشروع',
            'passing_score' => 50,
            'fallback_review_delay_seconds' => 300,
            'is_graduation_project' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $project = Project::query()->findOrFail($projectId);
        $this->grantProjectAccess($student, $project);
        $file = UploadedFile::fake()->createWithContent(
            'answer.pdf',
            file_get_contents(__DIR__.'/../Fixtures/pdf/lesson-12-pages-standard.pdf')
        );

        $submission = app(ProjectSubmissionService::class)->submit(
            $student,
            $project,
            null,
            [$file],
            'shared-storage-submission'
        );

        self::assertSame(
            'project-shared',
            data_get($submission->submission_metadata, 'storage_disk')
        );
        self::assertIsArray(config('filesystems.disks.project-shared'));
        self::assertSame('project-shared', $submission->submission_disk);
        Storage::disk('project-shared')->assertExists($submission->submission_file);

        // A later process can have a different default and must still read the
        // immutable disk recorded with the submission.
        config()->set('projects.submission_disk', 'local');
        $this->actingAs($admin)
            ->get(route('admin.project-submissions.download', $submission))
            ->assertOk()
            ->assertDownload('rokn-file.pdf');

        Storage::disk('project-shared')->deleteDirectory('');
    }

    private function grantProjectAccess(User $user, Project $project): Course
    {
        $course = $this->course();
        $plan = $this->paidPlanTerms($course);
        CourseEnrollment::query()->create([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'access_plan_id' => $plan['id'],
            'access_plan_snapshot' => $plan['snapshot'],
            'is_active' => true,
            'enrolled_at' => now(),
        ]);
        DB::table('course_sections')->insert([
            'course_id' => $course->id,
            'sectionable_type' => Project::class,
            'sectionable_id' => $project->id,
            'section_type' => 'project',
            'title_ar' => 'مشروع التطبيق',
            'order' => 2,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $course;
    }
}
