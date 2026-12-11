<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CourseAccessPlan;
use App\Models\CourseEnrollment;
use App\Models\CourseModule;
use App\Models\CourseSection;
use App\Models\Project;
use App\Models\ProjectSubmission;
use App\Models\User;
use App\Support\ProjectSubmissionEvaluationSnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

final class PortfolioEligibleProjectLookupTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_originating_passed_project_can_be_found_outside_the_first_page(): void
    {
        Http::preventStrayRequests();
        $owner = $this->learner();
        $peer = $this->learner();
        $course = Course::query()->forceCreate([
            'name_ar' => 'مشاريع للتجربة',
            'is_coming_soon' => false,
            ...$this->legacyTenant('courses'),
        ]);
        $module = CourseModule::query()->create([
            'course_id' => $course->id, 'title_ar' => 'مشاريع الكورس', 'order' => 1,
        ]);
        $ownedEnrollment = $this->enroll($owner, $course);
        $peerEnrollment = $this->enroll($peer, $course);
        $old = $this->passedProject($ownedEnrollment, $module, 1);
        for ($index = 2; $index <= 51; $index++) {
            $this->passedProject($ownedEnrollment, $module, $index);
        }
        $peersProject = $this->passedProject($peerEnrollment, $module, 52);
        $list = '/api/v1/portfolio/eligible-projects';
        $this->withToken($owner->generateApiToken())->getJson($list.'?per_page=50')
            ->assertOk()->assertJsonCount(50, 'data.items')
            ->assertJsonPath('data.pagination.total', 51)
            ->assertJsonMissing(['project_id' => $old->id]);

        $this->getJson($list.'?per_page=50&simple=1')->assertOk()
            ->assertJsonCount(50, 'data.items')->assertJsonPath('data.pagination.has_more', true);
        $this->getJson($list.'?per_page=50&simple=1&page=2')->assertOk()
            ->assertJsonCount(1, 'data.items')->assertJsonPath('data.pagination.has_more', false)
            ->assertJsonPath('data.items.0.project_id', $old->id);

        $this->getJson($list.'?per_page=50&page=2')
            ->assertOk()->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.pagination.current_page', 2)
            ->assertJsonPath('data.pagination.last_page', 2)
            ->assertJsonPath('data.items.0.project_id', $old->id);

        $this->getJson($list.'?source_project_id='.$old->id)
            ->assertOk()->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.project_id', $old->id)
            ->assertJsonPath('data.source_project_id', $old->id);

        $this->getJson($list.'?source_project_id='.$peersProject->id)
            ->assertOk()->assertJsonCount(0, 'data.items');
        $old->update(['requirements_text' => 'تعليمات المدرب الخاصة']);
        $this->postJson('/api/v1/portfolio', [
            'title' => 'أُضيف بالفعل', 'source_project_id' => $old->id, 'description' => '',
        ])->assertOk();
        self::assertSame('', (string) $owner->portfolioItems()->where('source_project_id', $old->id)->value('description'));
        $this->getJson($list.'?source_project_id='.$old->id)
            ->assertOk()->assertJsonCount(0, 'data.items');
        Http::assertNothingSent();
    }

    private function learner(): User
    {
        return User::query()->forceCreate([
            'email' => Str::uuid().'@example.test', 'name' => 'Synthetic learner',
            'role' => 'client', 'active' => true,
        ]);
    }

    private function enroll(User $learner, Course $course): CourseEnrollment
    {
        return CourseEnrollment::query()->forceCreate([
            'user_id' => $learner->id, 'course_id' => $course->id,
            'is_active' => true, 'enrolled_at' => now(),
            ...$this->legacyTenant('course_enrollments'),
        ]);
    }

    private function passedProject(CourseEnrollment $enrollment, CourseModule $module, int $order): Project
    {
        $project = Project::factory()->create();
        $section = CourseSection::factory()->project()->create([
            'course_id' => $module->course_id, 'module_id' => $module->id,
            'sectionable_type' => Project::class, 'sectionable_id' => $project->id, 'order' => $order,
        ]);
        ProjectSubmission::query()->forceCreate([
            'public_id' => (string) Str::uuid(),
            'idempotency_key' => (string) Str::uuid(),
            'user_id' => $enrollment->user_id,
            'project_id' => $project->id,
            'submitted_at' => now(),
            'review_status' => ProjectSubmission::STATUS_PASSED,
            'evaluation_snapshot' => ProjectSubmissionEvaluationSnapshot::capture(
                $project, $section, $enrollment, [
                    'project_feedback_level' => CourseAccessPlan::FEEDBACK_ENHANCED,
                    'project_feedback_token_budget' => 5000,
                    'project_feedback_budget_usd' => '0.20',
                    'project_feedback_reserve_usd' => '0.02',
                    'project_followup_message_limit' => 10,
                    'project_followup_token_budget' => 5000,
                    'project_followup_budget_usd' => '0.20',
                    'project_followup_reserve_usd' => '0.02',
                    'project_output_enabled' => true,
                ],
            ),
            'updated_at' => now()->addSeconds($order),
        ]);

        return $project;
    }

    private function legacyTenant(string $table): array
    {
        return Schema::hasColumn($table, 'tenant_id') ? ['tenant_id' => 1] : [];
    }
}
