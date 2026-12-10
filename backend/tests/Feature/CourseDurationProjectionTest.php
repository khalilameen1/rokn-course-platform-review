<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Lesson;
use App\Models\LessonMediaState;
use App\Models\Path;
use App\Services\AdminCoursePageService;
use Illuminate\Support\Facades\DB;
use Tests\Support\LearnerCourseApiTestCase;

final class CourseDurationProjectionTest extends LearnerCourseApiTestCase
{
    public function test_course_details_exposes_the_verified_total_duration_in_minutes(): void
    {
        $path = Path::create([
            'title_ar' => 'مسار المدة',
            'title_en' => 'Duration path',
        ]);
        $course = $this->course([
            'name_ar' => 'Duration course',
            'price' => 300,
            'is_coming_soon' => false,
            'is_catalog_visible' => true,
            'is_main_course' => true,
            'path_id' => $path->id,
        ]);
        $declaredLesson = Lesson::create([
            'list_id' => $course->id,
            'title' => 'Declared duration',
            'duration_minutes' => 12,
            'is_opened' => true,
        ]);
        $providerLesson = Lesson::create([
            'list_id' => $course->id,
            'title' => 'Provider duration',
            // The authored estimate must not override verified Bunny timing.
            'duration_minutes' => 1,
            'is_opened' => true,
            'video_source_type' => 'bunny',
            'bunny_video_id' => 'duration-test',
        ]);
        LessonMediaState::create([
            'lesson_id' => $providerLesson->id,
            'provider' => 'bunny',
            'provider_media_id' => 'duration-test',
            'status' => 'ready',
            'protocol' => 'hls',
            'duration_seconds' => 125,
            'integrity_status' => 'healthy',
            'last_reconciled_at' => now(),
        ]);

        $moduleId = DB::table('course_modules')->insertGetId([
            'course_id' => $course->id,
            'title' => 'Duration module',
            'order' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach ([$declaredLesson, $providerLesson] as $index => $lesson) {
            DB::table('course_sections')->insert([
                'course_id' => $course->id,
                'module_id' => $moduleId,
                'title' => 'Lesson '.($index + 1),
                'section_type' => 'lesson',
                'sectionable_type' => Lesson::class,
                'sectionable_id' => $lesson->id,
                'order' => $index + 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $this->getJson("/api/v1/courses/{$course->id}/details")
            ->assertOk()
            ->assertJsonPath('data.metadata.duration_minutes', 15)
            ->assertJsonMissingPath('data.metadata.preview_reels_count')
            ->assertJsonMissingPath('data.sections')
            ->assertJsonPath('data.modules.0.sections.1.content.duration_seconds', 125);

        $this->getJson('/api/v1/courses/list?per_page=50')
            ->assertOk()
            ->assertJsonPath('data.courses.0.id', $course->id)
            ->assertJsonPath('data.courses.0.metadata.duration_minutes', 15);

        $this->getJson('/api/v1/paths')
            ->assertOk()
            ->assertJsonPath('data.0.courses.0.id', $course->id)
            ->assertJsonPath('data.0.courses.0.metadata.duration_minutes', 15);

        $providerLesson->update(['bunny_video_id' => 'replacement-video']);

        $this->getJson("/api/v1/courses/{$course->id}/details")
            ->assertOk()
            ->assertJsonPath('data.metadata.duration_minutes', 13);
        $this->getJson('/api/v1/courses/list?per_page=50')
            ->assertOk()
            ->assertJsonPath('data.courses.0.metadata.duration_minutes', 13);
        $studio = app(AdminCoursePageService::class)->show($course, false, false, summaryOnly: true);
        self::assertSame(13, $studio['course']->duration_minutes_computed);
    }
}
