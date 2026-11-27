<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Lesson;
use Illuminate\Support\Facades\DB;
use Tests\Support\LearnerCourseApiTestCase;

final class CompactCourseSearchTest extends LearnerCourseApiTestCase
{
    public function test_compact_search_uses_keywords_without_exposing_commercial_terms(): void
    {
        $course = $this->course([
            'name_ar' => 'أساسيات التصميم',
            'name_en' => 'Design Basics',
            'description_ar' => 'كورس عملي',
            'price' => 900,
            'is_coming_soon' => false,
            'search_keywords_ar' => 'هوية بصرية شعارات',
        ]);
        $lesson = Lesson::create([
            'list_id' => $course->id,
            'title' => 'الخطوة الأولى',
            'title_ar' => 'الخطوة الأولى',
            'is_opened' => true,
        ]);
        $moduleId = DB::table('course_modules')->insertGetId([
            'course_id' => $course->id,
            'title' => 'المحتوى',
            'order' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('course_sections')->insert([
            'course_id' => $course->id,
            'module_id' => $moduleId,
            'title' => 'البداية',
            'section_type' => 'lesson',
            'sectionable_type' => Lesson::class,
            'sectionable_id' => $lesson->id,
            'order' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->withHeader('Accept-Language', 'ar')
            ->getJson('/api/v1/search/courses?q=شعارات')
            ->assertOk()
            ->assertJsonPath('data.items.0.course_id', $course->id)
            ->assertJsonPath('data.items.0.title', 'أساسيات التصميم')
            ->assertJsonMissingPath('data.items.0.price')
            ->assertJsonMissingPath('data.items.0.access_plans')
            ->assertJsonMissingPath('data.items.0.modules');
    }
}
