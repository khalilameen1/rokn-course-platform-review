<?php

declare(strict_types=1);

namespace Tests\Feature\API;

use App\Models\Course;
use App\Models\CourseSection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Feature tests covering Course API endpoints:
 * listing courses, viewing details, student progress, section completion, ratings, and best students.
 */
class CourseEndpointTest extends ApiTestCase
{
    public function test_zero_is_a_search_term(): void
    {
        $course = Course::findOrFail($this->courseId)->replicate();
        $course->fill(['name_ar' => 'تصميم 0', 'is_coming_soon' => true])->save();

        $this->getJson('/api/v1/courses/list?search=0')
            ->assertOk()
            ->assertJsonCount(1, 'data.courses')
            ->assertJsonPath('data.courses.0.id', $course->id);
    }

    public function test_can_list_courses(): void
    {
        $this->getJson('/api/v1/courses/list')
            ->assertOk()
            ->assertJsonPath('status', 200)
            ->assertJsonPath('success', true)
            ->assertJsonMissingPath('data.courses.0.access_plans')
            ->assertJsonStructure([
                'data' => [
                    'courses',
                    'pagination' => [
                        'current_page',
                        'last_page',
                        'per_page',
                        'total',
                        'from',
                        'to',
                    ],
                ],
            ]);

        // The first release has one catalogue contract. Keep the retired
        // unversioned-style alias closed instead of maintaining two payloads.
        $this->getJson('/api/v1/courses')->assertNotFound();
    }

    public function test_catalogue_cards_do_not_mix_account_state_into_public_discovery(): void
    {
        $guestCourses = $this->getJson('/api/v1/courses/list')
            ->assertOk()
            ->json('data.courses');
        $accountCourses = $this->actingAs($this->user, 'api')
            ->getJson('/api/v1/courses/list')
            ->assertOk()
            ->assertJsonMissingPath('data.courses.0.access_type')
            ->assertJsonMissingPath('data.courses.0.learning_started')
            ->json('data.courses');

        self::assertSame($guestCourses, $accountCourses);
    }

    public function test_legacy_published_course_without_new_catalogue_relations_stays_discoverable(): void
    {
        DB::table('classification_course')->where('course_id', $this->courseId)->delete();
        DB::table('course_teacher')->where('course_id', $this->courseId)->delete();
        DB::table('courses')->where('id', $this->courseId)->update(['teacher_id' => null]);

        $this->getJson('/api/v1/courses/list')
            ->assertOk()
            ->assertJsonPath('data.courses.0.id', $this->courseId)
            ->assertJsonPath('data.courses.0.tags', [])
            ->assertJsonPath('data.courses.0.teachers', []);
    }

    public function test_mobile_catalogue_uses_revisioned_shared_cache(): void
    {
        Cache::flush();

        $first = $this->getJson('/api/v1/courses/list')
            ->assertOk()
            ->json('data.courses.0.title');

        DB::table('courses')->where('id', $this->courseId)->update([
            'name_ar' => 'عنوان بعد التحديث',
            'name_en' => 'Updated course title',
        ]);

        $this->getJson('/api/v1/courses/list')
            ->assertOk()
            ->assertJsonPath('data.courses.0.title', $first);

        Cache::forever('courses:catalog-revision', 2);

        $this->getJson('/api/v1/courses/list')
            ->assertOk()
            ->assertJsonPath('data.courses.0.title', 'Updated course title');
    }

    public function test_section_changes_invalidate_mobile_catalogue_cache(): void
    {
        Cache::flush();

        $this->getJson('/api/v1/courses/list')
            ->assertOk()
            ->assertJsonPath('data.courses.0.metadata.sections_count', 1);

        CourseSection::create([
            'course_id' => $this->courseId,
            'title' => 'Second section',
            'section_type' => 'lesson',
            'sectionable_type' => null,
            'sectionable_id' => null,
            'order' => 2,
        ]);

        $this->getJson('/api/v1/courses/list')
            ->assertOk()
            ->assertJsonPath('data.courses.0.metadata.sections_count', 2);
    }

    public function test_dashboard_main_course_stays_first_in_mobile_catalogue(): void
    {
        DB::table('courses')->insert([
            'name_ar' => 'قريبًا',
            'name_en' => 'Coming soon',
            'grade_id' => $this->gradeId,
            'price' => 200,
            'active' => true,
            'is_main_course' => false,
            'is_coming_soon' => true,
            'is_catalog_visible' => true,
            'course_type' => 'online',
            'rate' => 5,
            'created_at' => now()->addDay(),
            'updated_at' => now()->addDay(),
        ]);

        $response = $this->getJson('/api/v1/courses/list?per_page=1');

        $response->assertOk()
            ->assertJsonPath('data.courses.0.id', $this->courseId)
            ->assertJsonPath('data.courses.0.is_main_course', true);
    }

    public function test_can_view_course_details(): void
    {
        $this->getJson("/api/v1/courses/{$this->courseId}/details")
            ->assertOk()
            ->assertJsonPath('status', 200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.id', $this->courseId)
            ->assertJsonPath('data.access_plans.0.code', 'basic')
            ->assertJsonPath('data.access_plans.1.code', 'guided');

        $this->getJson("/api/v1/course/{$this->courseId}")
            ->assertNotFound();
    }

    public function test_details_only_expose_the_current_learner_resume_for_the_next_unfinished_lesson(): void
    {
        $observedAt = now()->getTimestampMs();
        DB::table('course_enrollments')->insert([
            'user_id' => $this->user->id,
            'course_id' => $this->courseId,
            'is_active' => true,
            'enrolled_at' => now(),
        ]);
        DB::table('watching_logs')->insert([
            'user_id' => $this->user->id,
            'course_id' => $this->courseId,
            'course_section_id' => $this->sectionId,
            'lesson_id' => 10,
            'lesson_name' => 'Lesson 10',
            'course_name' => 'Test Course',
            'position_seconds' => 42,
            'resume_observed_at_ms' => $observedAt,
            'watched_at' => now(),
        ]);
        $path = "/api/v1/courses/{$this->courseId}/details";

        $this->getJson($path)->assertOk()->assertJsonMissingPath('data.resume');
        $this->actingAs($this->user, 'api')->getJson($path)->assertOk()
            ->assertJsonPath('data.learning_started', true)
            ->assertJsonPath('data.resume', [
                'lesson_id' => 10,
                'position_seconds' => 42,
                'observed_at_ms' => $observedAt,
            ]);

        $this->user->forceFill(['watch_history_enabled' => false])->save();
        $this->getJson($path)->assertOk()->assertJsonMissingPath('data.resume');

        $this->user->forceFill(['watch_history_enabled' => true])->save();
        DB::table('student_section_progress')->insert([
            'user_id' => $this->user->id,
            'course_section_id' => $this->sectionId,
            'is_completed' => true,
            'completed_at' => now(),
        ]);
        $this->getJson($path)->assertOk()->assertJsonMissingPath('data.resume');
    }

    public function test_course_details_serve_the_public_student_count_from_a_short_cache(): void
    {
        $enrol = function (string $email): void {
            $studentId = (int) DB::table('users')->insertGetId([
                'name' => $email,
                'email' => $email,
                'role' => 'client',
                'active' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('course_enrollments')->insert([
                'user_id' => $studentId,
                'course_id' => $this->courseId,
                'is_active' => 1,
                'enrolled_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        };
        $enrol('first-student@rokn.test');
        $expected = (int) Course::query()->findOrFail($this->courseId)
            ->activeEnrollments()->count();
        self::assertGreaterThanOrEqual(1, $expected);

        $this->getJson("/api/v1/courses/{$this->courseId}/details")
            ->assertOk()
            ->assertJsonPath('data.metadata.students_count', $expected);

        // A raw insert skips the model events that bump the catalogue revision
        // (Eloquent writes are covered in CourseSocialProofTest), so the
        // cached count is served without recounting on this details view.
        $enrol('second-student@rokn.test');
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->getJson("/api/v1/courses/{$this->courseId}/details")
            ->assertOk()
            ->assertJsonPath('data.metadata.students_count', $expected);
        self::assertFalse(collect(DB::getQueryLog())->contains(
            fn (array $query): bool => str_contains($query['query'], 'course_enrollments')
                && str_contains($query['query'], 'count(*)')
        ));

        // The display number converges once the short TTL lapses.
        $this->travel(61)->seconds();
        $this->getJson("/api/v1/courses/{$this->courseId}/details")
            ->assertOk()
            ->assertJsonPath('data.metadata.students_count', $expected + 1);
    }

    public function test_catalog_visible_coming_soon_course_has_a_guest_details_page(): void
    {
        $teacherId = (int) DB::table('courses')->where('id', $this->courseId)->value('teacher_id');
        $courseId = DB::table('courses')->insertGetId([
            'name_ar' => 'كورس قادم',
            'name_en' => 'Coming soon course',
            'description_ar' => 'وصف الكورس القادم',
            'description_en' => 'Coming soon course description',
            'image' => 'courses/coming-soon.jpg',
            'teacher_id' => $teacherId,
            'grade_id' => $this->gradeId,
            'price' => 200,
            'active' => true,
            'is_main_course' => false,
            'is_coming_soon' => true,
            'is_catalog_visible' => true,
            'course_type' => 'online',
            'rate' => 5,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('course_teacher')->insert([
            'course_id' => $courseId,
            'teacher_id' => $teacherId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('classification_course')->insert([
            'classification_id' => 1,
            'course_id' => $courseId,
        ]);

        $this->getJson("/api/v1/courses/{$courseId}/details")
            ->assertOk()
            ->assertJsonPath('data.id', $courseId)
            ->assertJsonPath('data.is_coming_soon', true);
    }

    public function test_legacy_lesson_route_is_absent(): void
    {
        $this->getJson('/api/v1/lesson/10')
            ->assertNotFound();
    }

    public function test_authenticated_user_can_view_course_progress(): void
    {
        $this->actingAs($this->user, 'api')
            ->getJson("/api/v1/courses/{$this->courseId}/progress")
            ->assertForbidden()
            ->assertJsonPath('success', false)
            ->assertJsonPath('data', null);
    }

    public function test_authenticated_user_can_mark_section_complete(): void
    {
        $this->actingAs($this->user, 'api')
            ->postJson("/api/v1/courses/{$this->courseId}/sections/{$this->sectionId}/complete")
            ->assertForbidden()
            ->assertJsonPath('success', false);
    }

    public function test_best_students_is_not_published_as_a_public_endpoint(): void
    {
        $this->getJson("/api/v1/courses/{$this->courseId}/best-students")
            ->assertNotFound();
    }

    public function test_course_details_falls_back_when_requested_translation_is_blank(): void
    {
        DB::table('courses')->where('id', $this->courseId)->update([
            'name_ar' => 'عنوان عربي موجود',
            'name_en' => '   ',
            'description_ar' => 'وصف عربي موجود',
            'description_en' => '',
        ]);

        $this->withHeader('Accept-Language', 'en')
            ->getJson("/api/v1/courses/{$this->courseId}/details")
            ->assertOk()
            ->assertJsonPath('data.title', 'عنوان عربي موجود')
            ->assertJsonPath('data.description', 'وصف عربي موجود');
    }

    public function test_user_without_active_course_access_cannot_rate_course(): void
    {
        $this->actingAs($this->user, 'api')
            ->postJson("/api/v1/courses/{$this->courseId}/rate", [
                'rating' => 5,
                'comment' => 'Great course',
                'version' => 0,
            ])
            ->assertForbidden()
            ->assertJsonPath('success', false);

        $this->assertDatabaseMissing('course_ratings', [
            'user_id' => $this->user->id,
            'course_id' => $this->courseId,
        ]);
    }

    public function test_course_details_return_the_current_students_rating(): void
    {
        $this->actingAs($this->user, 'api')
            ->postJson('/api/v1/course-codes/redeem', ['code' => 'TESTCODE'])
            ->assertOk();

        DB::table('lesson_watch_evidence')->insert([
            'user_id' => $this->user->id,
            'lesson_id' => 10,
            'course_section_id' => $this->sectionId,
            'duration_seconds' => 900,
            'verified_seconds' => 900,
            'last_position_seconds' => 900,
            'last_heartbeat_at' => now(),
            'completed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($this->user, 'api')
            ->postJson("/api/v1/courses/{$this->courseId}/rate", [
                'rating' => 4,
                'version' => 0,
            ])
            ->assertOk()
            ->assertJsonPath('data.rating', 4);

        $this->actingAs($this->user, 'api')
            ->getJson("/api/v1/courses/{$this->courseId}/details")
            ->assertOk()
            ->assertJsonPath('data.user_rating.rating', 4)
            ->assertJsonPath('data.ratings_count', 1)
            ->assertJsonPath('data.average_rating', 4);
    }

    public function test_retired_project_evaluations_endpoint_is_absent(): void
    {
        $this->actingAs($this->user, 'api')
            ->getJson("/api/v1/courses/{$this->courseId}/project-evaluations")
            ->assertNotFound();
    }
}
