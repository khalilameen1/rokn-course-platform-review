<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Http\Middleware\AppFrontNameSpace;
use App\Http\Middleware\WebsiteVisitorCount;
use App\Models\Course;
use App\Models\User;
use App\Services\CoursePlanAuthoringService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

abstract class LearnerCourseApiTestCase extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([AppFrontNameSpace::class, WebsiteVisitorCount::class]);
    }

    protected function user(array $attributes = []): User
    {
        $user = new User;
        $user->forceFill(array_merge([
            'name' => 'Parity Student',
            'email' => 'parity-'.str()->uuid().'@example.test',
            'role' => 'client',
            'active' => true,
            'social_provider' => 'google',
            'social_id' => (string) str()->uuid(),
        ], $attributes));
        $user->save();

        return $user;
    }

    protected function course(array $attributes): Course
    {
        $teacher = $this->user(['role' => 'teacher']);
        $course = new Course;
        $course->forceFill(array_merge([
            'tenant_id' => 1,
            'teacher_id' => $teacher->id,
            'description_ar' => 'محتوى تعليمي واضح',
            'description_en' => 'Clear learning content',
            'image' => 'courses/parity-cover.jpg',
            'is_catalog_visible' => true,
        ], $attributes));
        $course->save();

        DB::table('course_teacher')->insert([
            'course_id' => $course->id,
            'teacher_id' => $teacher->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $classificationId = DB::table('classifications')->insertGetId([
            'name_ar' => 'التعلّم',
            'name_en' => 'Learning',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('classification_course')->insert([
            'classification_id' => $classificationId,
            'course_id' => $course->id,
        ]);
        app(CoursePlanAuthoringService::class)->createDefaults($course);

        return $course;
    }
}
