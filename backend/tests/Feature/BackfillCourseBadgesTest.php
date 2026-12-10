<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\CourseCompleted;
use App\Listeners\AwardLevelBadge;
use App\Models\Course;
use App\Models\FinancialEntitlementHold;
use App\Models\Lesson;
use App\Models\Level;
use App\Models\Order;
use App\Models\StudentSectionProgress;
use App\Models\User;
use App\Services\AppArtworkService;
use App\Support\PublicDiskUrl;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

final class BackfillCourseBadgesTest extends TestCase
{
    use RefreshDatabase;

    public function test_backfill_previews_and_grants_a_badge_for_existing_completion_only_once(): void
    {
        $course = $this->course();
        $learner = $this->enroll($course, 'eligible');
        $uncompleted = $this->enroll($course, 'uncompleted', [
            'completed_curriculum_revision' => null,
            'curriculum_completed_at' => null,
        ]);
        $revoked = $this->enroll($course, 'revoked', ['is_active' => false]);
        $expired = $this->enroll($course, 'expired', ['expires_at' => now()->subDay()]);
        $held = $this->enroll($course, 'held');
        $this->holdCoursePayment($course, $held);
        $deleted = $this->enroll($course, 'deleted');
        $deleted->delete();
        $otherCourse = $this->course();
        $otherStudent = $this->enroll($otherCourse, 'other-course');
        $arguments = ['course' => $course->id];

        $this->artisan('badges:backfill', $arguments + ['--dry-run' => true])
            ->expectsOutput('Eligible learners: 1')->assertSuccessful();
        $this->assertDatabaseCount('user_level', 0);

        $this->artisan('badges:backfill', $arguments)
            ->expectsOutput('Badges granted: 1')->assertSuccessful();
        $this->artisan('badges:backfill', $arguments)
            ->expectsOutput('Badges granted: 0')->assertSuccessful();
        $this->assertDatabaseCount('user_level', 1);
        $this->assertDatabaseHas('user_level', [
            'user_id' => $learner->id,
            'course_id' => $course->id,
            'level_id' => $course->level_id,
        ]);
        foreach ([$uncompleted, $revoked, $expired, $held, $deleted, $otherStudent] as $excluded) {
            $this->assertDatabaseMissing('user_level', ['user_id' => $excluded->id]);
        }

        $this->actingAs($learner, 'api')->getJson('/api/v1/user/profile?include_badges=1')
            ->assertOk()
            ->assertJsonCount(1, 'data.earned_badges')
            ->assertJsonPath('data.earned_badges.0.level_id', (int) $course->level_id);
    }

    public function test_draft_course_cannot_grant_badges(): void
    {
        $course = $this->course();
        $course->forceFill(['is_coming_soon' => true])->save();
        $this->enroll($course, 'draft');

        $this->artisan('badges:backfill', ['course' => $course->id])
            ->expectsOutput('The course must be published and configured to award a badge.')->assertFailed();
        $this->assertDatabaseCount('user_level', 0);
    }

    public function test_profile_loads_badge_image_fallbacks_in_one_query(): void
    {
        $default = $this->course();
        $learner = $this->enroll($default, 'badge-images');
        $defaultLevel = Level::query()->findOrFail($default->level_id);
        $featured = $this->course();
        Level::query()->findOrFail($featured->level_id)->photo()->create([
            'path' => 'badges/previously-uploaded.png',
            'type' => 'featured',
        ]);
        $explicit = $this->course();
        $explicitImage = 'https://assets.example.test/current-badge.png';
        Level::query()->findOrFail($explicit->level_id)->update(['badge_image' => $explicitImage]);
        $explicitLevel = Level::query()->findOrFail($explicit->level_id);
        $explicitLevel->photo()->create(['path' => 'badges/old-explicit.png', 'type' => 'featured']);

        $sameLevelCourses = [$default, $this->course($defaultLevel), $this->course($defaultLevel)];
        foreach ([$featured, $explicit, ...$sameLevelCourses] as $course) {
            app(AwardLevelBadge::class)->handle(new CourseCompleted($learner, $course));
        }

        // Match production's lazy loading setting while measuring the existing endpoint.
        Model::preventLazyLoading(false);
        DB::enableQueryLog();
        try {
            $response = $this->actingAs($learner, 'api')->getJson('/api/v1/user/profile?include_badges=1');
            $morph = $defaultLevel->getMorphClass();
            $photoQueries = collect(DB::getQueryLog())->filter(fn (array $query): bool => str_contains($query['query'], 'photos') && in_array($morph, $query['bindings'], true)
            )->count();
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
            Model::preventLazyLoading();
        }

        $response->assertOk()->assertJsonCount(5, 'data.earned_badges');
        $images = collect($response->json('data.earned_badges'))->pluck('badge_image', 'course_id');
        foreach ($sameLevelCourses as $course) {
            self::assertSame(app(AppArtworkService::class)->levelDefault(1), $images[$course->id]);
        }
        self::assertSame(PublicDiskUrl::from('badges/previously-uploaded.png'), $images[$featured->id]);
        self::assertSame($explicitImage, $images[$explicit->id]);
        self::assertSame(1, $photoQueries, 'Fallback badge photos must be loaded together.');

        $this->actingAs($learner->fresh(), 'api')->getJson('/api/v1/user/profile?include_badges=1')
            ->assertOk()->assertJsonCount(5, 'data.earned_badges');
    }

    public function test_profile_returns_badges_only_when_requested_and_progress_stays_in_learning(): void
    {
        $course = $this->course();
        $learner = $this->enroll($course, 'learning-profile');
        StudentSectionProgress::query()->create([
            'user_id' => $learner->id,
            'course_section_id' => $course->sections()->sole()->id,
            'is_completed' => true,
            'completed_at' => now()->subDay(),
        ]);
        $this->artisan('badges:backfill', ['course' => $course->id])->assertSuccessful();

        $this->actingAs($learner, 'api')->getJson('/api/v1/user/profile?include_learning=1')
            ->assertOk()
            ->assertJsonPath('data.id', $learner->id)
            ->assertJsonMissingPath('data.courses')
            ->assertJsonMissingPath('data.lesson_progress')
            ->assertJsonMissingPath('data.earned_badges');

        $this->getJson('/api/v1/user/profile?include_badges=1')
            ->assertOk()
            ->assertJsonCount(1, 'data.earned_badges')
            ->assertJsonPath('data.earned_badges.0.course_id', $course->id);

        $this->getJson("/api/v1/courses/{$course->id}/progress")
            ->assertOk()
            ->assertJsonPath('data.progress.completed_sections', 1)
            ->assertJsonPath('data.progress.is_completed', true);
    }

    private function course(?Level $level = null): Course
    {
        $level ??= Level::query()->create(['name_ar' => 'شارة اختبار', 'name_en' => 'Audit badge', 'order' => 1]);
        $course = new Course;
        $course->forceFill([
            'name_ar' => 'كورس مهني',
            'name_en' => 'Professional course',
            'is_coming_soon' => false,
            'last_published_authoring_version' => 2,
            'published_at' => now(),
            'level_id' => $level->id,
            'awards_badge' => true,
            'badge_track' => 'professional',
        ] + $this->tenantFixture('courses'))->save();
        $module = $course->modules()->create(['title' => 'وحدة الاختبار']);
        $lesson = Lesson::query()->create(['title' => 'درس الاختبار']);
        $course->sections()->create([
            'title' => 'درس الاختبار',
            'module_id' => $module->id,
            'sectionable_type' => Lesson::class,
            'sectionable_id' => $lesson->id,
        ]);

        return $course;
    }

    private function enroll(Course $course, string $label, array $overrides = []): User
    {
        $user = new User;
        $user->forceFill([
            'name_ar' => 'طالب اختبار',
            'email' => "badge-{$label}@example.test",
            'role' => 'client',
            'active' => true,
        ])->save();
        DB::table('course_enrollments')->insert($overrides + [
            'user_id' => $user->id,
            'course_id' => $course->id,
            'is_active' => true,
            'enrolled_at' => now()->subWeek(),
            'completed_curriculum_revision' => 1,
            'curriculum_completed_at' => now()->subDay(),
            'completed_with_projects' => true,
            'created_at' => now()->subWeek(),
            'updated_at' => now()->subDay(),
        ] + $this->tenantFixture('course_enrollments'));

        return $user;
    }

    private function tenantFixture(string $table): array
    {
        return Schema::hasColumn($table, 'tenant_id') ? ['tenant_id' => 1] : [];
    }

    private function holdCoursePayment(Course $course, User $user): void
    {
        $order = Order::query()->create([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'payment_method' => Order::PAYMENT_METHOD_WALLET,
            'status' => Order::STATUS_APPROVED,
            'financial_status' => Order::FINANCIAL_CHARGEBACK,
            'amount' => 250,
            'final_amount' => 250,
        ]);
        $enrollment = $course->enrollments()->where('user_id', $user->id)->sole();
        $enrollment->forceFill(['order_id' => $order->id])->save();
        FinancialEntitlementHold::query()->create([
            'public_id' => (string) Str::uuid(),
            'user_id' => $user->id,
            'course_id' => $course->id,
            'course_order_id' => $order->id,
            'source_order_id' => $order->id,
            'enrollment_id' => $enrollment->id,
            'status' => FinancialEntitlementHold::STATUS_ACTIVE,
            'entitlement_scope' => 'course',
            'held_at' => now(),
        ]);
    }
}
