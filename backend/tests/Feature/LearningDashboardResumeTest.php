<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Lesson;
use Illuminate\Support\Facades\DB;
use Tests\Support\LearnerCourseApiTestCase;

final class LearningDashboardResumeTest extends LearnerCourseApiTestCase
{
    public function test_learning_dashboard_returns_only_a_valid_resume_projection(): void
    {
        $user = $this->user([
            'watch_history_enabled' => true,
        ]);
        $course = $this->course([
            'name_ar' => 'كورس الاستئناف',
            'price' => 300,
            'is_coming_soon' => false,
        ]);
        $lesson = Lesson::create([
            'list_id' => $course->id,
            'title' => 'الدرس الحالي',
            'title_ar' => 'الدرس الحالي',
            'is_opened' => false,
        ]);
        $moduleId = DB::table('course_modules')->insertGetId([
            'course_id' => $course->id,
            'title' => 'المحتوى',
            'order' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $sectionId = DB::table('course_sections')->insertGetId([
            'course_id' => $course->id,
            'module_id' => $moduleId,
            'title' => 'القسم الحالي',
            'section_type' => 'lesson',
            'sectionable_type' => Lesson::class,
            'sectionable_id' => $lesson->id,
            'order' => 2,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $nextLesson = Lesson::create([
            'list_id' => $course->id,
            'title' => 'الدرس التالي',
            'title_ar' => 'الدرس التالي',
            'is_opened' => false,
        ]);
        $nextSectionId = DB::table('course_sections')->insertGetId([
            'course_id' => $course->id,
            'module_id' => $moduleId,
            'title' => 'الدرس التالي',
            'title_ar' => 'الدرس التالي',
            'section_type' => 'lesson',
            'sectionable_type' => Lesson::class,
            'sectionable_id' => $nextLesson->id,
            'order' => 3,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('course_enrollments')->insert([
            'tenant_id' => 1,
            'user_id' => $user->id,
            'course_id' => $course->id,
            'is_active' => true,
            'access_granted_at' => now()->subDay(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($user, 'api')->getJson('/api/v1/learning/courses')
            ->assertOk()
            ->assertJsonPath('data.items.0.learning_started', false)
            ->assertJsonPath('data.items.0.resume.available', false);

        DB::table('watching_logs')->insert([
            'user_id' => $user->id,
            'lesson_id' => $lesson->id,
            'lesson_name' => 'الدرس الحالي',
            'course_id' => $course->id,
            'course_section_id' => $sectionId,
            'course_name' => 'كورس الاستئناف',
            'position_seconds' => 42,
            'duration_seconds' => 120,
            'watched_at' => now(),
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

        $this->actingAs($user, 'api')->getJson('/api/v1/learning/courses')
            ->assertOk()
            ->assertJsonPath('data.items.0.learning_started', true)
            ->assertJsonPath('data.items.0.resume.available', true)
            ->assertJsonPath('data.items.0.resume.lesson_id', $lesson->id)
            ->assertJsonPath('data.items.0.resume.position_seconds', 42)
            ->assertJsonPath('data.items.0.resume.progress_percentage', 35)
            ->assertJsonPath('data.items.0.next_section.course_section_id', $nextSectionId)
            ->assertJsonPath('data.items.0.next_section.id', $nextLesson->id)
            ->assertJsonPath('data.items.0.next_section.type', 'lesson')
            ->assertJsonMissingPath('data.items.0.resume.video_url');
    }
}
