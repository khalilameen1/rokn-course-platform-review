<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Middleware\AppFrontNameSpace;
use App\Models\Course;
use App\Models\CourseEnrollment;
use App\Models\CourseModule;
use App\Models\CourseSection;
use App\Models\Project;
use App\Models\User;
use App\Services\ProjectSubmissionOrchestrator;
use App\Services\ProjectSubmissionService;
use App\Support\UploadBudget;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\UnableToWriteFile;
use Tests\TestCase;

final class ProjectSubmissionBudgetTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // The orphan ledger must really commit before file I/O, so no outer
        // test transaction may wrap this submission lifecycle.
        $this->artisan('migrate:fresh')->assertExitCode(0);
    }

    private function submissionFixture(): array
    {
        Queue::fake();
        Http::preventStrayRequests();
        config()->set('projects.submission_disk', 'project-budget-local');
        config()->set('filesystems.disks.project-budget-local', ['driver' => 'local', 'throw' => true]);
        Storage::fake('project-budget-local');
        $user = User::query()->forceCreate(['name_ar' => 'الطالب', 'role' => 'client', 'active' => true]);
        $course = Course::factory()->make();
        $course->forceFill(['tenant_id' => 1, 'is_coming_soon' => false])->save();
        $project = Project::factory()->create();
        $module = CourseModule::query()->create(['course_id' => $course->id, 'title_ar' => 'الوحدة', 'order' => 1]);
        CourseSection::factory()->project()->create([
            'course_id' => $course->id, 'sectionable_type' => Project::class, 'sectionable_id' => $project->id,
            'module_id' => $module->id,
        ]);
        CourseEnrollment::query()->forceCreate([
            'tenant_id' => 1, 'user_id' => $user->id, 'course_id' => $course->id,
            'is_active' => true, 'enrolled_at' => now(), 'access_granted_at' => now(),
        ]);
        $project->load('section.course');

        return [$user, $project];
    }

    public function test_upload_slots_resume_and_finalize_without_rewriting_received_files(): void
    {
        [$user, $project] = $this->submissionFixture();
        $this->withoutMiddleware([AppFrontNameSpace::class]);
        $this->actingAs($user, 'api')->withHeader('X-Rokn-Trainer-Flow', 'on-demand');
        config(['product_features.definitions.project_uploads.default_enabled' => true]);
        $url = "/api/v1/projects/{$project->id}/submissions";
        $key = ['client_submission_id' => 'two-images'];
        $project->update(['submission_allowed_mime_types' => ['text/plain']]);
        $first = UploadedFile::fake()->createWithContent('brief.txt', str_repeat('I selected a dark backdrop to keep attention on the food. ', 22));
        $second = UploadedFile::fake()->createWithContent('layout.txt', str_repeat('The headline sits above the product photo and the offer below. ', 22));
        $postFile = fn ($index, $file) => $this->postJson($url.'/uploads', [...$key, 'slot' => $index, 'file' => $file])
            ->assertOk()->json('data.id');
        $one = $postFile(0, $first);
        $this->getJson($url.'/uploads?client_submission_id=two-images')->assertOk()->assertJsonPath('data.slots.0', $one);
        $this->getJson($url.'/uploads?client_submission_id=other')->assertOk()->assertJsonMissing([$one]);
        self::assertSame($one, $postFile(0, $first));
        $allocation = DB::table('ai_input_attachments')->where('public_id', $one);
        $allocation->update(['status' => 'allocating']);
        $this->postJson($url.'/uploads', [...$key, 'slot' => 0, 'file' => $first])
            ->assertStatus(503)->assertHeader('Retry-After', '3');
        $this->postJson($url.'/uploads', [...$key, 'slot' => 0, 'file' => $second])
            ->assertConflict();
        $allocation->update(['status' => 'ready']);
        self::assertSame($one, $postFile(0, $first));
        $two = $postFile(1, $second);
        $this->postJson($url, [...$key, 'submission_attachment_ids' => [$one, $two]], ['Idempotency-Key' => 'another-attempt'])
            ->assertUnprocessable()->assertJsonValidationErrors('client_submission_id');
        $this->postJson($url, [...$key, 'submission_attachment_ids' => [$two, $one]])->assertUnprocessable();
        $response = $this->postJson($url, [
            ...$key, 'submission_attachment_ids' => [$one, $two],
            'metadata' => ['app_version' => '1.0'],
        ]);
        $response->assertStatus(202);
        $metadata = json_decode(DB::table('project_submissions')->value('submission_metadata'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['app_version' => '1.0'], $metadata['client']);
        self::assertArrayNotHasKey('app_version', $metadata);
        self::assertSame(2, DB::table('ai_input_attachments')->whereNotNull('owner_id')->count());
        DB::table('ai_input_attachments')->whereNotNull('owner_id')->delete();
        $this->postJson($url, [...$key, 'submission_attachment_ids' => [$one, $two]])
            ->assertStatus(202)->assertJsonPath('data.id', $response->json('data.id'));
        $this->postJson($url, [...$key, 'submission_attachment_ids' => [$two, $one]])
            ->assertConflict();
        self::assertCount(2, Storage::disk('project-budget-local')->allFiles());
        self::assertSame(1, DB::table('project_submissions')->count());
    }

    public function test_direct_submission_owners_preserve_the_supplied_budget_and_a_fresh_attempt_can_retry(): void
    {
        [$user, $project] = $this->submissionFixture();
        $image = UploadedFile::fake()->image('work.jpg', 600, 600);
        $elapsed = 0.0;
        $clock = static function () use (&$elapsed): float {
            return $elapsed;
        };
        $expired = UploadBudget::start(16, $clock);
        $elapsed = 17.0;

        foreach ([ProjectSubmissionService::class, ProjectSubmissionOrchestrator::class] as $owner) {
            try {
                app($owner)->submit($user, $project, null, [$image], 'budget-retry', [], $expired);
                self::fail('Submission reset or dropped the supplied upload budget.');
            } catch (UnableToWriteFile) {
                self::assertSame(0, DB::table('project_submissions')->count());
                self::assertSame(0, DB::table('account_file_deletions')->count());
                self::assertSame([], Storage::disk('project-budget-local')->allFiles());
            }
        }

        $result = app(ProjectSubmissionOrchestrator::class)->submit(
            $user, $project, null, [$image], 'budget-retry', [], UploadBudget::start(16, $clock), trainerRequested: true
        );
        self::assertSame('submitted', $result['state']);
        self::assertTrue((bool) $result['submission']->fresh()->trainer_requested);
        self::assertSame(1, DB::table('project_submissions')->count());
        self::assertCount(1, Storage::disk('project-budget-local')->allFiles());

        // An acknowledged replay is not another upload and is independent of
        // whether the old attempt's transfer budget is now exhausted.
        $replay = app(ProjectSubmissionOrchestrator::class)->submit(
            $user, $project, null, [$image], 'budget-retry', [], $expired
        );
        self::assertSame($result['submission']->id, $replay['submission']->id);
        self::assertSame(1, DB::table('project_submissions')->count());
        self::assertCount(1, Storage::disk('project-budget-local')->allFiles());
    }
}
