<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\RecoverPendingCertificate;
use App\Models\AccountFileDeletion;
use App\Models\Certificate;
use App\Models\Course;
use App\Models\Project;
use App\Models\ProjectSubmission;
use App\Models\User;
use App\Services\CertificateArtworkRenderer;
use App\Services\CertificateEligibilityService;
use App\Services\CertificateService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CertificateSnapshot;
use Tests\Support\EnrolledCourseWorkflowTestCase;

final class CertificateIssuanceRecoveryTest extends EnrolledCourseWorkflowTestCase
{
    private ?string $certificateDiskRoot = null;

    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('orders', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('financial_status');
            $table->unsignedInteger('unrecovered_coins')->default(0);
            $table->softDeletes();
        });
        Schema::create('certificates', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('course_id');
            $table->unsignedBigInteger('project_id')->nullable();
            $table->string('holder_name')->nullable();
            $table->string('course_name')->nullable();
            $table->string('certificate_text_template_key', 32)->nullable();
            $table->string('certificate_text')->nullable();
            $table->string('certificate_design_version', 32)->nullable();
            $table->string('certificate_completion_text')->nullable();
            $table->unsignedBigInteger('certificate_curriculum_revision')->nullable();
            $table->json('certificate_project_evidence')->nullable();
            $table->json('certificate_qr_snapshot')->nullable();
            $table->string('image_path');
            $table->uuid('generation_lease_id')->nullable()->index();
            $table->timestamp('generated_at')->nullable();
            $table->string('status')->default('active');
            $table->string('verification_level', 24)->default('completion');
            $table->timestamp('revoked_at')->nullable();
            $table->unsignedTinyInteger('recovery_attempts')->default(0);
            $table->timestamp('recovery_next_attempt_at')->nullable();
            $table->timestamp('recovery_failed_at')->nullable();
            $table->string('recovery_failure_code', 64)->nullable();
            $table->timestamp('artifact_checked_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'course_id']);
        });
        Schema::create('portfolio_items', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('course_id')->nullable();
            $table->unsignedBigInteger('source_project_id')->nullable();
            $table->string('title')->nullable();
            $table->text('description')->nullable();
            $table->string('slug')->nullable();
            $table->string('role')->nullable();
            $table->json('tools')->nullable();
            $table->string('external_url')->nullable();
            $table->date('completed_at')->nullable();
            $table->boolean('is_public')->default(true);
            $table->boolean('is_featured')->default(false);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });
        Schema::create('portfolio_media', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('portfolio_item_id');
            $table->string('file_path');
            $table->string('file_type');
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });
        Schema::create('portfolio_publications', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->unique();
            $table->unsignedBigInteger('revision');
            $table->string('content_hash', 64);
            $table->longText('content');
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
        });
        Schema::create('levels', function (Blueprint $table): void {
            $table->id();
            $table->string('name_ar')->nullable();
            $table->string('name_en')->nullable();
            $table->string('badge_image')->nullable();
            $table->unsignedInteger('order')->default(1);
            $table->timestamps();
        });
        Schema::create('user_level', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('level_id');
            $table->unsignedBigInteger('course_id');
            $table->timestamp('earned_at')->nullable();
            $table->timestamps();
        });
        Schema::create('course_authoring_revisions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('canonical_course_id');
            $table->unsignedBigInteger('revision_course_id');
            $table->unsignedBigInteger('base_authoring_version');
            $table->unsignedBigInteger('published_authoring_version')->nullable();
            $table->string('status', 16)->default('draft');
            $table->string('active_slot', 80)->nullable()->unique();
            $table->uuid('clone_key')->unique();
            $table->timestamps();
        });
        Schema::create('course_authoring_revision_entities', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('course_authoring_revision_id');
            $table->string('entity_type', 120);
            $table->unsignedBigInteger('source_entity_id');
            $table->unsignedBigInteger('revision_entity_id');
            $table->boolean('survives_publish')->default(false);
            $table->boolean('carries_learner_state')->default(false);
            $table->unsignedBigInteger('learner_root_entity_id')->nullable();
        });
        Schema::create('student_section_progress', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('course_section_id');
            $table->boolean('is_completed')->default(false);
            $table->timestamps();
        });
        Schema::create('projects', function (Blueprint $table): void {
            $table->id();
            $table->boolean('is_graduation_project')->default(false);
            $table->timestamps();
        });
        Schema::create('project_submissions', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('project_id');
            $table->string('idempotency_key', 100);
            $table->text('submission_text')->nullable();
            $table->string('submission_file')->nullable();
            $table->string('original_file_name')->nullable();
            $table->string('mime_type', 120)->nullable();
            $table->unsignedBigInteger('file_size')->nullable();
            $table->json('submission_metadata')->nullable();
            $table->string('effort_status', 30)->default('unknown');
            $table->string('review_status', 30)->default('pending');
            $table->string('review_source', 40)->nullable();
            $table->unsignedTinyInteger('score')->nullable();
            $table->text('feedback')->nullable();
            $table->timestamp('submitted_at');
            $table->timestamp('auto_pass_at')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'project_id', 'idempotency_key']);
        });
        Schema::create('project_submission_review_decisions', function (Blueprint $table): void {
            $table->id();
            $table->uuid('decision_id')->unique();
            $table->unsignedBigInteger('submission_id');
            $table->unsignedInteger('sequence');
            $table->string('status', 30);
            $table->unsignedTinyInteger('score')->nullable();
            $table->text('feedback')->nullable();
            $table->string('source', 40);
            $table->unsignedBigInteger('reviewer_id')->nullable();
            $table->string('reviewer_role', 24)->nullable();
            $table->timestamp('decided_at');
            $table->json('decision_metadata')->nullable();
            $table->timestamp('created_at')->nullable();
        });
        Schema::create('user_project_evaluations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('project_id');
            $table->boolean('passed')->default(false);
            $table->timestamps();
        });
        (require database_path('migrations/2026_09_13_180000_add_portfolio_prepublication_review.php'))->up();
        (require database_path('migrations/2026_08_07_000022_create_account_file_deletions_table.php'))->up();
        Log::spy();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        if ($this->certificateDiskRoot) {
            File::deleteDirectory($this->certificateDiskRoot);
        }
        foreach ([
            'account_file_deletions',
            'user_project_evaluations',
            'portfolio_publications',
            'portfolio_media',
            'portfolio_items',
            'user_level',
            'levels',
            'course_authoring_revision_entities',
            'course_authoring_revisions',
            'project_submission_review_decisions',
            'project_submissions',
            'projects',
            'student_section_progress',
            'certificates',
        ] as $table) {
            Schema::dropIfExists($table);
        }
        parent::tearDown();
    }

    public function test_new_course_revision_cannot_revoke_earned_certificate_eligibility(): void
    {
        $user = $this->user('grandfathered-graduate@example.com');
        $course = $this->course();
        $course->forceFill([
            'authoring_version' => 4,
            'last_published_authoring_version' => 4,
        ])->save();
        DB::table('course_enrollments')->insert([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'is_active' => true,
            'completed_curriculum_revision' => 4,
            'curriculum_completed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Revision 5 is being authored and contains a new unfinished section.
        // The earned revision 4 remains the certificate contract.
        $course->forceFill([
            'is_coming_soon' => true,
            'authoring_version' => 5,
            'last_published_authoring_version' => 4,
        ])->save();
        DB::table('course_sections')->insert([
            'course_id' => $course->id,
            'module_id' => DB::table('course_modules')
                ->where('course_id', $course->id)
                ->value('id'),
            'section_type' => 'lesson',
            'order' => 99,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $eligibility = app(CertificateEligibilityService::class)->for($user, $course->fresh());

        self::assertTrue($eligibility['included']);
        self::assertTrue($eligibility['available']);
        self::assertSame('ready', $eligibility['reason']);
    }

    public function test_pending_certificate_is_recovered_to_configured_shared_disk(): void
    {
        $this->certificateDiskRoot = sys_get_temp_dir().DIRECTORY_SEPARATOR.'rokn-certificate-'.uniqid('', true);
        File::ensureDirectoryExists($this->certificateDiskRoot);
        config()->set('filesystems.disks.certificate-test', [
            'driver' => 'local',
            'root' => $this->certificateDiskRoot,
            'url' => 'https://cdn.example.test/certificates',
            'visibility' => 'public',
        ]);
        Storage::forgetDisk('certificate-test');
        config()->set('certificate.disk', 'certificate-test');
        // Windows file modes do not represent private visibility. Observe the
        // storage boundary while retaining the real artifact write and reads.
        $storage = Storage::disk('certificate-test');
        $observedStorage = Mockery::mock($storage);
        $observedStorage->shouldReceive('put')->twice()->andReturnUsing(
            function (string $path, string $bytes, array $options) use ($storage): bool {
                self::assertSame(['visibility' => 'private'], $options);

                return $storage->put($path, $bytes, $options);
            }
        );
        Storage::set('certificate-test', $observedStorage);

        $user = $this->user('certificate@example.com');
        $course = $this->course();
        $course->forceFill(['certificate_text_template_key' => 'projects'])->save();
        DB::table('course_enrollments')->insert([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $pending = Certificate::query()->create([
            'public_id' => '11111111-2222-4333-8444-555555555555',
            ...CertificateSnapshot::attributes('11111111-2222-4333-8444-555555555555'),
            'user_id' => $user->id,
            'course_id' => $course->id,
            'holder_name' => 'طالب ركن',
            'course_name' => (string) $course->name_ar,
            'certificate_text_template_key' => 'projects',
            'verification_level' => 'completion',
            'image_path' => 'pending',
            'generated_at' => now(),
            'status' => 'active',
        ]);

        $certificate = app(CertificateService::class)->generate($user, $course);

        self::assertNotNull($certificate);
        self::assertSame($pending->id, $certificate->id);
        self::assertSame('projects', $certificate->certificate_text_template_key);
        self::assertSame(
            'أتم كورس',
            $certificate->certificate_text
        );
        self::assertNotSame('pending', $certificate->image_path);
        Storage::disk('certificate-test')->assertExists($certificate->image_path);
        self::assertMatchesRegularExpression(
            '/^certificates\/certificate_'.preg_quote($pending->public_id, '/').'_[a-f0-9]{32}\.png$/',
            $certificate->image_path
        );
        self::assertNull($certificate->generation_lease_id);
        self::assertTrue(AccountFileDeletion::query()
            ->where('disk', 'certificate-test')
            ->where('path_hash', hash('sha256', $certificate->image_path))
            ->exists());

        $this->get('/c/'.$certificate->public_id)
            ->assertOk()
            ->assertSee((string) $certificate->public_id)
            ->assertSee('شهادة سارية');

        $firstArtifact = Storage::disk('certificate-test')->get($certificate->image_path);
        $originalPaper = getimagesize(resource_path(CertificateArtworkRenderer::PAPER_ASSET));
        self::assertSame(array_slice($originalPaper, 0, 2), array_slice(getimagesizefromstring($firstArtifact), 0, 2));
        Storage::disk('certificate-test')->delete($certificate->image_path);
        // Recovery belongs to the issued row. Even if a later deployment no
        // longer recognises the course's live selection, a complete immutable
        // snapshot must still rebuild the exact artifact.
        $course->forceFill(['certificate_text_template_key' => 'removed-template'])->save();

        $recovered = app(CertificateService::class)->generate($user, $course);

        self::assertNotNull($recovered);
        self::assertSame('projects', $recovered->certificate_text_template_key);
        self::assertSame(
            'أتم كورس',
            $recovered->certificate_text
        );
        self::assertSame(
            hash('sha256', $firstArtifact),
            hash(
                'sha256',
                Storage::disk('certificate-test')->get($recovered->image_path)
            )
        );
    }

    public function test_new_certificate_snapshots_the_locked_course_revision_not_a_stale_model(): void
    {
        $this->certificateDiskRoot = sys_get_temp_dir().DIRECTORY_SEPARATOR.'rokn-certificate-'.uniqid('', true);
        File::ensureDirectoryExists($this->certificateDiskRoot);
        config()->set('filesystems.disks.certificate-test', [
            'driver' => 'local',
            'root' => $this->certificateDiskRoot,
            'url' => 'https://cdn.example.test/certificates',
            'visibility' => 'public',
        ]);
        Storage::forgetDisk('certificate-test');
        config()->set('certificate.disk', 'certificate-test');

        $user = $this->user('certificate-revision@example.com');
        $course = $this->course();
        $projectId = DB::table('projects')->insertGetId([
            'is_graduation_project' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $sectionId = (int) DB::table('course_sections')
            ->where('course_id', $course->id)
            ->value('id');
        DB::table('course_sections')->where('id', $sectionId)->update([
            'section_type' => 'project',
            'sectionable_type' => Project::class,
            'sectionable_id' => $projectId,
        ]);
        DB::table('course_enrollments')->insert([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('student_section_progress')->insert([
            'user_id' => $user->id,
            'course_section_id' => $sectionId,
            'is_completed' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('project_submissions')->insert([
            'public_id' => (string) Str::uuid(),
            'user_id' => $user->id,
            'project_id' => $projectId,
            'idempotency_key' => 'certificate-project-'.$projectId,
            'review_status' => ProjectSubmission::STATUS_PASSED,
            'submitted_at' => now(),
            'reviewed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // This model still carries the old selection while the committed
        // course revision has moved to the projects wording.
        self::assertSame('completion', $course->certificate_text_template_key);
        DB::table('courses')->where('id', $course->id)->update([
            'certificate_text_template_key' => 'projects',
            'updated_at' => now(),
        ]);

        $certificate = app(CertificateService::class)->generate(
            $user,
            $course,
            'أحمد حسن علي'
        );

        self::assertNotNull($certificate);
        self::assertSame('projects', $certificate->certificate_text_template_key);
        self::assertSame(
            'أتم كورس',
            $certificate->certificate_text
        );
        self::assertSame('editorial_v3', $certificate->certificate_design_version);
    }

    public function test_long_course_title_survives_reservation_and_background_artifact_generation(): void
    {
        Storage::fake('public');
        config()->set('certificate.disk', 'public');
        $user = $this->user('long-certificate-title@rokn.test');
        $course = $this->course();
        $title = str_repeat('W', 248).' مونتاج';
        DB::table('courses')->where('id', $course->id)->update(['name_ar' => $title]);
        DB::table('course_enrollments')->insert([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'is_active' => true,
            'completed_curriculum_revision' => 1,
            'curriculum_completed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $service = app(CertificateService::class);
        $certificate = $service->generate($user, $course, 'أحمد حسن علي', false);
        self::assertNotNull($certificate);
        self::assertSame('pending', $certificate->image_path);

        (new RecoverPendingCertificate($certificate->id))->handle($service);

        $certificate->refresh();
        self::assertSame($title, $certificate->course_name);
        self::assertTrue($certificate->hasStoredArtifact());
    }

    #[DataProvider('certificateDeliveryOrders')]
    public function test_issue_retry_and_account_return_keep_one_credential_before_and_after_render(array $delivery): void
    {
        Queue::fake();
        Storage::fake('public');
        config()->set('certificate.disk', 'public');
        $owner = $this->user('graduate@rokn.test');
        $other = $this->user('other-learner@rokn.test');
        $course = $this->course();
        DB::table('course_enrollments')->insert([
            'user_id' => $owner->id, 'course_id' => $course->id, 'is_active' => true,
            'completed_curriculum_revision' => 1, 'curriculum_completed_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $name = 'أحمد حسن علي';
        $status = "/api/v1/certificates/{$course->id}";
        $list = '/api/v1/certificates?shelf=1';
        $issued = $this->actingAs($owner, 'api')->postJson($status.'/issue', ['holder_name' => $name])
            ->assertAccepted()->assertJsonPath('data.certificate.holder_name', $name);
        $publicId = $issued->json('data.public_id');
        $worker = Queue::pushed(RecoverPendingCertificate::class)->sole();

        $ready = false;
        foreach ($delivery as $event) {
            if ($event === 'render') {
                app()->call([$worker, 'handle']);
                $ready = true;

                continue;
            }

            if ($event === 'reopen') {
                $this->actingAs($other, 'api')->getJson($status)->assertNotFound();
                $this->getJson($list)->assertOk()->assertJsonCount(0, 'data');
                $this->actingAs($owner, 'api')->getJson($list)->assertOk()->assertJsonCount(1, 'data')
                    ->assertJsonPath('data.0.public_id', $publicId)
                    ->assertJsonPath('data.0.status', $ready ? 'active' : 'pending');
                $response = $this->getJson($status);
            } else {
                $response = $this->postJson($status.'/issue', ['holder_name' => 'محمود محمد سالم']);
            }
            $response->assertStatus($ready ? 200 : 202)->assertJsonPath('data.public_id', $publicId)
                ->assertJsonPath($ready ? 'data.holder_name' : 'data.certificate.holder_name', $name);
        }

        $credential = Certificate::query()->sole();
        self::assertSame($publicId, $credential->public_id);
        self::assertSame($owner->id, $credential->user_id);
        $files = Storage::disk('public')->allFiles('certificates');
        Storage::disk('public')->assertExists($credential->image_path);
        app()->call([$worker, 'handle']);
        self::assertSame($files, Storage::disk('public')->allFiles('certificates'));
        $this->get('/c/'.$publicId)->assertOk()->assertSee($name);

        $credential->update(['revoked_at' => now()]);
        app()->call([$worker, 'handle']);
        $this->postJson($status.'/issue', ['holder_name' => $name])->assertGone();
        $this->getJson($list)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.public_id', $publicId)->assertJsonPath('data.0.status', 'revoked');
        self::assertSame($publicId, Certificate::query()->sole()->public_id);
        self::assertSame($files, Storage::disk('public')->allFiles('certificates'));
    }

    /** @return iterable<string, array{list<string>}> */
    public static function certificateDeliveryOrders(): iterable
    {
        $events = ['reopen', 'retry', 'render'];
        foreach ($events as $first) {
            foreach (array_diff($events, [$first]) as $second) {
                $last = array_values(array_diff($events, [$first, $second]))[0];

                yield "$first, $second, $last" => [[$first, $second, $last]];
            }
        }
    }

    public function test_recovery_releases_a_stale_generation_lease_before_retrying(): void
    {
        Storage::fake('certificate-recovery-test');
        config()->set('certificate.disk', 'certificate-recovery-test');
        config()->set('operations.certificate_recovery_stale_minutes', 5);

        $user = $this->user('stale-certificate-lease@example.com');
        $course = $this->course();
        $certificate = Certificate::query()->create([
            'public_id' => '21111111-2222-4333-8444-555555555555',
            ...CertificateSnapshot::attributes('21111111-2222-4333-8444-555555555555'),
            'user_id' => $user->id,
            'course_id' => $course->id,
            'holder_name' => 'طالب ركن',
            'course_name' => (string) $course->name_ar,
            'certificate_text_template_key' => 'completion',
            'image_path' => 'pending',
            'generation_lease_id' => '31111111-2222-4333-8444-555555555555',
            'generated_at' => now()->subHour(),
            'status' => 'active',
        ]);
        Certificate::query()->whereKey($certificate->id)->update([
            'updated_at' => now()->subMinutes(10),
        ]);

        $service = Mockery::mock(CertificateService::class);
        $service->shouldReceive('generate')
            ->once()
            ->withArgs(function (User $resolvedUser, Course $resolvedCourse) use (
                $user,
                $course,
                $certificate
            ): bool {
                self::assertSame($user->id, $resolvedUser->id);
                self::assertSame($course->id, $resolvedCourse->id);

                $pending = Certificate::query()->findOrFail($certificate->id);
                self::assertNull($pending->generation_lease_id);
                Storage::disk('certificate-recovery-test')->put(
                    'certificates/recovered.png',
                    'certificate-bytes'
                );
                $pending->forceFill([
                    'image_path' => 'certificates/recovered.png',
                ])->save();

                return true;
            })
            ->andReturnUsing(fn (): Certificate => Certificate::query()
                ->findOrFail($certificate->id));

        (new RecoverPendingCertificate((int) $certificate->id))->handle($service);

        $certificate->refresh();
        self::assertSame('certificates/recovered.png', $certificate->image_path);
        self::assertSame(1, $certificate->recovery_attempts);
    }

    public function test_recovery_does_not_steal_a_live_generation_lease(): void
    {
        config()->set('operations.certificate_recovery_stale_minutes', 5);

        $user = $this->user('live-certificate-lease@example.com');
        $course = $this->course();
        $certificate = Certificate::query()->create([
            'public_id' => '41111111-2222-4333-8444-555555555555',
            ...CertificateSnapshot::attributes('41111111-2222-4333-8444-555555555555'),
            'user_id' => $user->id,
            'course_id' => $course->id,
            'holder_name' => 'طالب ركن',
            'course_name' => (string) $course->name_ar,
            'certificate_text_template_key' => 'completion',
            'image_path' => 'pending',
            'generation_lease_id' => '51111111-2222-4333-8444-555555555555',
            'generated_at' => now()->subHour(),
            'status' => 'active',
        ]);
        $leaseUpdatedAt = $certificate->updated_at?->format('Y-m-d H:i:s.u');

        $service = Mockery::mock(CertificateService::class);
        $service->shouldNotReceive('generate');

        (new RecoverPendingCertificate((int) $certificate->id))->handle($service);

        $certificate->refresh();
        self::assertSame(
            '51111111-2222-4333-8444-555555555555',
            $certificate->generation_lease_id
        );
        self::assertSame(0, $certificate->recovery_attempts);
        self::assertSame(
            $leaseUpdatedAt,
            $certificate->updated_at?->format('Y-m-d H:i:s.u')
        );
    }
}
