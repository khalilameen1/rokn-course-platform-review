<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Resources\CourseResource;
use App\Models\Course;
use App\Models\CourseEnrollment;
use App\Models\CourseModule;
use App\Models\CoursePdf;
use App\Models\CourseSection;
use App\Models\Lesson;
use App\Models\LessonMediaState;
use App\Models\Project;
use App\Models\ProjectSubmission;
use App\Models\Setting;
use App\Models\User;
use App\Services\CourseSectionAccessService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class CourseContentSecurityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('settings', function (Blueprint $table): void {
            $table->id();
            $table->boolean('enforce_course_section_order')->default(true);
            $table->boolean('bunny_enabled')->default(false);
            $table->string('bunny_api_key')->nullable();
            $table->string('bunny_library_id')->nullable();
            $table->string('bunny_cdn_hostname')->nullable();
            $table->text('bunny_api_key_secret')->nullable();
            $table->text('bunny_security_key_secret')->nullable();
            $table->timestamps();
        });
        Schema::create('course_enrollments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('course_id');
            $table->unsignedBigInteger('order_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamp('enrolled_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('access_granted_at')->nullable();
            $table->timestamps();
        });
        Schema::create('course_modules', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('course_id');
            $table->unsignedInteger('order');
            $table->timestamps();
        });
        Schema::create('courses', function (Blueprint $table): void {
            $table->id();
            $table->string('name_ar')->nullable();
            $table->boolean('is_coming_soon')->default(false);
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('course_authoring_revisions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('canonical_course_id');
            $table->unsignedBigInteger('revision_course_id')->unique();
            $table->unsignedBigInteger('base_authoring_version');
            $table->unsignedBigInteger('published_authoring_version')->nullable();
            $table->string('status', 16)->default('draft');
            $table->string('active_slot', 80)->nullable()->unique();
            $table->uuid('clone_key')->unique();
            $table->timestamp('published_at')->nullable();
            $table->timestamp('retain_until')->nullable();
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
        Schema::create('course_sections', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('course_id');
            $table->unsignedBigInteger('module_id')->nullable();
            $table->nullableMorphs('sectionable');
            $table->unsignedInteger('order')->default(1);
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('student_section_progress', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('course_section_id');
            $table->boolean('is_completed')->default(false);
            $table->timestamps();
        });
        Schema::create('project_submissions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('project_id');
            $table->string('review_status', 30)->default('pending');
            $table->timestamp('submitted_at')->nullable();
            $table->timestamps();
        });
        Schema::create('project_submission_review_decisions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('submission_id');
            $table->unsignedInteger('sequence');
            $table->string('status', 30);
            $table->unsignedTinyInteger('score')->nullable();
            $table->text('feedback')->nullable();
            $table->string('source', 40)->nullable();
            $table->string('decision_id')->nullable();
            $table->json('decision_metadata')->nullable();
            $table->timestamp('decided_at')->nullable();
        });
        Schema::create('course_ratings', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('course_id');
            $table->unsignedTinyInteger('rating');
            $table->text('comment')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('lesson_media_states', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('lesson_id')->unique();
            $table->string('provider', 32)->default('bunny');
            $table->string('provider_media_id')->nullable();
            $table->string('status', 24)->default('unknown');
            $table->string('protocol', 16)->nullable();
            $table->unsignedInteger('duration_seconds')->nullable();
            $table->json('available_qualities')->nullable();
            $table->json('manifest')->nullable();
            $table->timestamp('last_probe_at')->nullable();
            $table->string('last_error_code', 64)->nullable();
            $table->text('last_error_message')->nullable();
            $table->unsignedSmallInteger('retry_count')->default(0);
            $table->string('integrity_status', 24)->default('unknown');
            $table->json('integrity_issues')->nullable();
            $table->timestamp('last_reconciled_at')->nullable();
            $table->timestamp('quarantined_at')->nullable();
            $table->timestamps();
        });
        Schema::create('lesson_watch_evidence', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('lesson_id');
            $table->unsignedBigInteger('course_section_id');
            $table->unsignedInteger('duration_seconds')->nullable();
            $table->unsignedInteger('verified_seconds')->default(0);
            $table->json('watched_ranges')->nullable();
            $table->unsignedInteger('last_position_seconds')->default(0);
            $table->timestamp('last_heartbeat_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'lesson_id']);
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('lesson_watch_evidence');
        Schema::dropIfExists('lesson_media_states');
        Schema::dropIfExists('course_ratings');
        Schema::dropIfExists('project_submission_review_decisions');
        Schema::dropIfExists('project_submissions');
        Schema::dropIfExists('student_section_progress');
        Schema::dropIfExists('course_enrollments');
        Schema::dropIfExists('course_sections');
        Schema::dropIfExists('course_authoring_revision_entities');
        Schema::dropIfExists('course_authoring_revisions');
        Schema::dropIfExists('course_modules');
        Schema::dropIfExists('courses');
        Schema::dropIfExists('settings');

        parent::tearDown();
    }

    public function test_project_gated_steps_keep_map_metadata_without_content_or_module_attachments(): void
    {
        config()->set('bunny.stream_api_key', 'test-stream-key');
        config()->set('bunny.library_id', '123');
        config()->set('bunny.cdn_hostname', 'video.example.test');
        config()->set('bunny.token_auth_key', 'test-token-key');

        Setting::create([
            'bunny_enabled' => true,
        ]);

        $user = new User;
        $user->forceFill(['id' => 42, 'active' => true]);
        $user->exists = true;

        CourseEnrollment::create([
            'user_id' => 42,
            'course_id' => 77,
            'is_active' => true,
            'enrolled_at' => now(),
            'access_granted_at' => now(),
        ]);

        $course = new Course;
        $course->forceFill([
            'id' => 77,
            'name_ar' => 'اختبار حماية المحتوى',
            'description_ar' => 'وصف عام',
            'price' => 4000,
            'is_main_course' => true,
            'is_coming_soon' => false,
            'path_id' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $course->exists = true;
        $course->setRelation('classifications', collect());
        $course->setRelation('teachers', collect());
        $course->setRelation('ratings', collect());
        $course->setRelation('coursePath', null);
        $course->setRelation('photo', null);
        $pdf = new CoursePdf;
        $pdf->forceFill([
            'id' => 301,
            'course_id' => 77,
            'title' => 'ملف الكورس',
            'file_path' => 'courses/77/workbook.pdf',
            'storage_disk' => 'course-pdfs-shared',
            'file_size' => 1024,
            'order' => 1,
            'is_active' => true,
            'updated_at' => now(),
        ]);
        $pdf->exists = true;
        $course->setRelation('activePdfs', collect([$pdf]));

        $openLesson = $this->lesson(11, false, 'open-guid');
        $lockedLesson = $this->lesson(12, false, 'locked-guid');
        $previewLesson = $this->lesson(13, true, 'preview-guid');
        $processingLesson = $this->lesson(14, false, 'processing-guid');
        $processingLesson->mediaState->status = 'processing';

        $processing = $this->section(105, 1, 201, $processingLesson, 'مقطع قيد التجهيز');
        $first = $this->section(101, 2, 201, $openLesson, 'مقطع متاح للمشاهدة');
        $locked = $this->section(102, 2, 202, $lockedLesson, 'عنوان الخطوة المقفولة');
        $preview = $this->section(103, 3, 203, $previewLesson, 'معاينة مجانية');
        $projectGate = new CourseSection;
        $projectGate->forceFill([
            'id' => 104,
            'course_id' => 77,
            'module_id' => 201,
            'title_ar' => 'مشروع العبور',
            'section_type' => 'project',
            'sectionable_type' => Project::class,
            'sectionable_id' => 401,
            'order' => 3,
        ]);
        $projectGate->exists = true;
        $projectGate->setRelation('sectionable', null);

        $openModule = $this->module(201, 1, $first);
        $openModule->setRelation('sections', collect([$processing, $first, $projectGate]));
        $lockedModule = $this->module(202, 2, $locked);
        $previewModule = $this->module(203, 3, $preview);
        foreach ([$openModule, $lockedModule, $previewModule] as $module) {
            DB::table('course_modules')->insert([
                'id' => $module->id,
                'course_id' => 77,
                'order' => $module->order,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
        $course->setRelation('modules', collect([$openModule, $lockedModule, $previewModule]));

        $payload = (new CourseResource($course))
            ->withLearningContext(
                $user,
                collect(),
                [
                    'has_learning_access' => true,
                    'project_feedback_level' => 'pass_only',
                ],
                CourseEnrollment::query()->first()
            )
            ->resolve(request());

        self::assertArrayNotHasKey('sections', $payload);
        self::assertSame('عنوان الخطوة المقفولة', $payload['modules'][1]['sections'][0]['title']);
        self::assertTrue($payload['modules'][1]['sections'][0]['is_locked']);
        self::assertArrayNotHasKey('content', $payload['modules'][1]['sections'][0]);
        self::assertSame('media_not_ready', $payload['modules'][0]['sections'][0]['lock_reason']);
        self::assertArrayNotHasKey('content', $payload['modules'][0]['sections'][0]);
        self::assertFalse($payload['modules'][0]['sections'][1]['is_locked']);
        self::assertNull($payload['modules'][0]['sections'][1]['content']['bunny_video_url']);

        // An explicit free preview is the only locked step allowed to carry a
        // playable URL.
        self::assertTrue($payload['modules'][2]['sections'][0]['is_locked']);
        self::assertTrue($payload['modules'][2]['sections'][0]['is_preview']);
        self::assertStringContainsString(
            'preview-guid',
            $payload['modules'][2]['sections'][0]['content']['bunny_video_url']
        );

        self::assertSame(1, $payload['attachments_count']);
        self::assertCount(1, $payload['attachments']);
        self::assertSame(301, $payload['attachments'][0]['id']);
        self::assertArrayNotHasKey('attachments_count', $payload['modules'][1]);
        self::assertTrue($payload['modules'][1]['is_locked']);
        self::assertArrayNotHasKey('attachments_link', $payload['modules'][1]);
        self::assertArrayNotHasKey('attachments', $payload['modules'][1]);
        self::assertArrayNotHasKey('content', $payload['modules'][1]['sections'][0]);

        self::assertFalse($payload['modules'][0]['is_locked']);
        self::assertArrayNotHasKey('attachments_link', $payload['modules'][0]);
        self::assertArrayNotHasKey('attachments', $payload['modules'][0]);
        self::assertFalse($payload['modules'][2]['is_locked']);
        self::assertArrayNotHasKey('attachments_link', $payload['modules'][2]);
    }

    public function test_reels_remain_open_while_an_unpassed_project_is_the_only_progression_gate(): void
    {
        // This legacy setting used to turn every reel into a sequential gate.
        // The product contract now keeps ordinary reels freely scrollable and
        // reserves progression locks for authored projects.
        DB::table('settings')->insert([
            'enforce_course_section_order' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('course_modules')->insert([
            ['id' => 201, 'course_id' => 77, 'order' => 1, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 202, 'course_id' => 77, 'order' => 2, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $first = $this->section(101, 1, 201, $this->lesson(11, false, 'first'), 'الأول');
        $nextReel = $this->section(102, 2, 201, $this->lesson(12, false, 'next'), 'التالي');
        $project = new CourseSection;
        $project->forceFill([
            'id' => 103,
            'course_id' => 77,
            'module_id' => 201,
            'section_type' => 'project',
            'sectionable_type' => Project::class,
            'sectionable_id' => 401,
            'order' => 3,
        ]);
        $laterModuleFirst = $this->section(104, 1, 202, $this->lesson(13, false, 'later'), 'بعد المشروع');

        $states = app(CourseSectionAccessService::class)->sectionLockStatus(
            collect([$laterModuleFirst, $project, $nextReel, $first]),
            collect(),
            42
        )->keyBy('section_id');

        self::assertFalse($states[101]['is_locked']);
        self::assertFalse($states[102]['is_locked']);
        self::assertFalse($states[103]['is_locked']);
        self::assertTrue($states[104]['is_locked']);
        self::assertSame('module_project_not_passed', $states[104]['lock_reason']);
    }

    public function test_every_project_in_previous_module_must_pass_before_next_module(): void
    {
        DB::table('course_modules')->insert([
            [
                'id' => 301,
                'course_id' => 77,
                'order' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 302,
                'course_id' => 77,
                'order' => 2,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);
        $firstProject = new CourseSection;
        $firstProject->forceFill([
            'id' => 201,
            'course_id' => 77,
            'module_id' => 301,
            'section_type' => 'project',
            'sectionable_type' => Project::class,
            'sectionable_id' => 401,
            'order' => 1,
        ]);
        $secondProject = new CourseSection;
        $secondProject->forceFill([
            'id' => 202,
            'course_id' => 77,
            'module_id' => 301,
            'section_type' => 'project',
            'sectionable_type' => Project::class,
            'sectionable_id' => 402,
            'order' => 2,
        ]);
        $nextLesson = $this->section(
            203,
            1,
            302,
            $this->lesson(21, false, 'next-module'),
            'الوحدة التالية'
        );
        DB::table('project_submissions')->insert([
            'user_id' => 42,
            'project_id' => 401,
            'review_status' => ProjectSubmission::STATUS_PASSED,
            'submitted_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $states = app(CourseSectionAccessService::class)->sectionLockStatus(
            collect([$nextLesson, $secondProject, $firstProject]),
            collect([201, 202]),
            42
        )->keyBy('section_id');

        self::assertTrue($states[203]['is_locked']);
        self::assertSame('module_project_not_passed', $states[203]['lock_reason']);
    }

    public function test_unpassed_crossing_project_locks_every_later_reel(): void
    {
        DB::table('course_modules')->insert([
            ['id' => 401, 'course_id' => 77, 'order' => 1, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 402, 'course_id' => 77, 'order' => 2, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 403, 'course_id' => 77, 'order' => 3, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $firstLesson = $this->section(
            301,
            1,
            401,
            $this->lesson(31, false, 'unordered-first'),
            'درس غير مكتمل'
        );
        $project = new CourseSection;
        $project->forceFill([
            'id' => 302,
            'course_id' => 77,
            'module_id' => 401,
            'section_type' => 'project',
            'sectionable_type' => Project::class,
            'sectionable_id' => 501,
            'order' => 2,
        ]);
        $nextModuleFirst = $this->section(
            303,
            1,
            402,
            $this->lesson(32, false, 'after-project'),
            'أول درس بعد مشروع العبور'
        );
        $nextModuleSecond = $this->section(
            304,
            2,
            402,
            $this->lesson(33, false, 'after-project-second'),
            'ثاني درس بعد مشروع العبور'
        );
        $thirdModuleLesson = $this->section(
            305,
            1,
            403,
            $this->lesson(34, false, 'third-module'),
            'الوحدة الثالثة بلا مشروع جديد'
        );

        $states = app(CourseSectionAccessService::class)->sectionLockStatus(
            collect([
                $thirdModuleLesson,
                $nextModuleSecond,
                $nextModuleFirst,
                $project,
                $firstLesson,
            ]),
            // A stale derived progress row must not impersonate a passed
            // project when the review outcome is still absent.
            collect([$project->id]),
            42
        )->keyBy('section_id');

        self::assertFalse($states[302]['is_locked']);
        self::assertTrue($states[303]['is_locked']);
        self::assertSame('module_project_not_passed', $states[303]['lock_reason']);
        self::assertTrue($states[304]['is_locked']);
        self::assertSame('module_project_not_passed', $states[304]['lock_reason']);
        self::assertTrue($states[305]['is_locked']);
        self::assertSame('module_project_not_passed', $states[305]['lock_reason']);
        self::assertFalse($states[302]['is_completed']);

        DB::table('project_submissions')->insert([
            'user_id' => 42,
            'project_id' => 501,
            'review_status' => ProjectSubmission::STATUS_PASSED,
            'submitted_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $afterPass = app(CourseSectionAccessService::class)->sectionLockStatus(
            collect([
                $thirdModuleLesson,
                $nextModuleSecond,
                $nextModuleFirst,
                $project,
                $firstLesson,
            ]),
            // The committed review is authoritative even if progress repair
            // has not populated the project section row yet.
            collect(),
            42
        )->keyBy('section_id');

        self::assertTrue($afterPass[302]['is_completed']);
        self::assertFalse($afterPass[303]['is_locked']);
        self::assertFalse($afterPass[304]['is_locked']);
        self::assertFalse($afterPass[305]['is_locked']);
    }

    public function test_playback_access_service_cannot_skip_a_crossing_project(): void
    {
        DB::table('courses')->insert([
            'id' => 77,
            'name_ar' => 'اختبار بوابة التشغيل',
            'is_coming_soon' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('course_modules')->insert([
            ['id' => 401, 'course_id' => 77, 'order' => 1, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 402, 'course_id' => 77, 'order' => 2, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 403, 'course_id' => 77, 'order' => 3, 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('course_sections')->insert([
            [
                'id' => 301,
                'course_id' => 77,
                'module_id' => 401,
                'sectionable_type' => Lesson::class,
                'sectionable_id' => 31,
                'order' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 306,
                'course_id' => 77,
                'module_id' => 401,
                'sectionable_type' => Lesson::class,
                'sectionable_id' => 35,
                'order' => 2,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 302,
                'course_id' => 77,
                'module_id' => 401,
                'sectionable_type' => Project::class,
                'sectionable_id' => 501,
                'order' => 3,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 303,
                'course_id' => 77,
                'module_id' => 402,
                'sectionable_type' => Lesson::class,
                'sectionable_id' => 32,
                'order' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 304,
                'course_id' => 77,
                'module_id' => 402,
                'sectionable_type' => Lesson::class,
                'sectionable_id' => 33,
                'order' => 2,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 305,
                'course_id' => 77,
                'module_id' => 403,
                'sectionable_type' => Lesson::class,
                'sectionable_id' => 34,
                'order' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);
        CourseEnrollment::create([
            'user_id' => 42,
            'course_id' => 77,
            'is_active' => true,
            'enrolled_at' => now(),
            'access_granted_at' => now(),
        ]);

        $user = new User;
        $user->forceFill(['id' => 42, 'active' => true]);
        $user->exists = true;
        $access = app(CourseSectionAccessService::class);

        $ordinaryReel = $access->sectionAccessState(
            $user,
            CourseSection::query()->findOrFail(306)
        );
        self::assertTrue($ordinaryReel['can_access']);
        self::assertFalse($ordinaryReel['is_locked']);
        self::assertNull($ordinaryReel['lock_reason']);

        foreach ([304, 305] as $sectionId) {
            $state = $access->sectionAccessState(
                $user,
                CourseSection::query()->findOrFail($sectionId)
            );

            self::assertFalse($state['can_access']);
            self::assertTrue($state['is_locked']);
            self::assertSame('module_project_not_passed', $state['lock_reason']);
        }

        DB::table('project_submissions')->insert([
            'user_id' => 42,
            'project_id' => 501,
            'review_status' => ProjectSubmission::STATUS_PASSED,
            'submitted_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach ([304, 305] as $sectionId) {
            $state = $access->sectionAccessState(
                $user,
                CourseSection::query()->findOrFail($sectionId)
            );

            self::assertTrue($state['can_access']);
            self::assertFalse($state['is_locked']);
            self::assertNull($state['lock_reason']);
        }
    }

    private function lesson(int $id, bool $isPreview, string $guid): Lesson
    {
        $lesson = new Lesson;
        $lesson->forceFill([
            'id' => $id,
            'title_ar' => "درس {$id}",
            'description_ar' => "وصف {$id}",
            'is_opened' => $isPreview,
            'video_source_type' => 'bunny',
            'bunny_video_id' => $guid,
            'thumbnail_path' => "thumbnails/{$id}.jpg",
            'duration_minutes' => 2,
        ]);
        $lesson->exists = true;
        $mediaState = new LessonMediaState;
        $mediaState->forceFill([
            'lesson_id' => $id,
            'provider_media_id' => $guid,
            'status' => 'ready',
            'integrity_status' => 'verified',
            'last_reconciled_at' => now(),
            'duration_seconds' => 120,
        ]);
        $mediaState->exists = true;
        $lesson->setRelation('mediaState', $mediaState);

        return $lesson;
    }

    private function section(
        int $id,
        int $order,
        int $moduleId,
        Lesson $lesson,
        string $title
    ): CourseSection {
        $section = new CourseSection;
        $section->forceFill([
            'id' => $id,
            'course_id' => 77,
            'module_id' => $moduleId,
            'title_ar' => $title,
            'section_type' => 'lesson',
            'sectionable_type' => Lesson::class,
            'sectionable_id' => $lesson->id,
            'order' => $order,
        ]);
        $section->exists = true;
        $section->setRelation('sectionable', $lesson);

        return $section;
    }

    private function module(
        int $id,
        int $order,
        CourseSection $section
    ): CourseModule {
        $module = new CourseModule;
        $module->forceFill([
            'id' => $id,
            'course_id' => 77,
            'title_ar' => "وحدة {$id}",
            'description_ar' => "وصف الوحدة {$id}",
            'order' => $order,
        ]);
        $module->exists = true;
        $module->setRelation('sections', collect([$section]));

        return $module;
    }
}
