<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Lesson;
use Illuminate\Support\Facades\DB;
use Tests\Support\LearnerCourseApiTestCase;

final class PublicCourseCatalogueTest extends LearnerCourseApiTestCase
{
    public function test_guest_catalogue_is_real_and_bounded(): void
    {
        $classificationId = DB::table('classifications')->insertGetId([
            'name_ar' => 'الأكثر مشاهدة',
            'name_en' => 'Most watched',
            'show_on_home' => true,
            'home_order' => 2,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $laterRow = DB::table('classifications')->insertGetId([
            'name_ar' => 'التصميم',
            'name_en' => 'Design',
            'show_on_home' => true,
            'home_order' => 1,
        ]);
        DB::table('classifications')->insert([
            'name_ar' => 'صف فارغ',
            'name_en' => 'Empty',
            'show_on_home' => true,
        ]);
        for ($index = 1; $index <= 31; $index++) {
            $course = $this->course(['name_ar' => 'كورس '.$index, 'is_main_course' => $index === 1, 'home_sort_order' => $index]);
            DB::table('classification_course')->insert([
                'classification_id' => $index === 31 ? $laterRow : $classificationId,
                'course_id' => $course->id,
            ]);
            $this->addLesson($course);
        }

        $response = $this->withHeader('Accept-Language', 'ar')
            ->getJson('/api/v1/courses/list?per_page=30')
            ->assertOk()
            ->assertJsonPath('success', true);

        self::assertCount(30, $response->json('data.courses'));
        self::assertNotContains($course->id, collect($response->json('data.courses'))->pluck('id')->all());
        self::assertSame([$laterRow, $classificationId], collect($response->json('data.home_rows'))->pluck('id')->all());
        $this->getJson('/api/v1/search/courses?classification_id='.$laterRow)->assertOk()
            ->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.course_id', $course->id);
        $this->getJson('/api/v1/courses/list?page=2&per_page=30')->assertOk()->assertJsonMissingPath('data.home_rows');
    }

    public function test_public_course_list_includes_published_and_announced_coming_soon_only(): void
    {
        $published = $this->course(['name_ar' => 'منشور']);
        $this->addLesson($published);
        $announced = $this->course([
            'name_ar' => 'قريبًا ومُعلن',
            'is_coming_soon' => true,
            'is_catalog_visible' => true,
        ]);
        $hiddenDraft = $this->course([
            'name_ar' => 'مسودة داخلية',
            'is_coming_soon' => true,
            'is_catalog_visible' => false,
        ]);

        $response = $this->getJson('/api/v1/courses/list?per_page=50')
            ->assertOk()
            ->assertJsonPath('success', true);

        $ids = collect($response->json('data.courses'))->pluck('id')->map(fn ($id) => (int) $id);
        self::assertTrue($ids->contains($published->id));
        self::assertTrue($ids->contains($announced->id));
        self::assertFalse($ids->contains($hiddenDraft->id));
    }

    private function addLesson(Course $course): void
    {
        $module = $course->modules()->create(['title' => 'المحتوى', 'order' => 1]);
        $lesson = Lesson::create(['list_id' => $course->id, 'title' => 'الدرس الأول']);
        $course->sections()->create([
            'module_id' => $module->id,
            'section_type' => 'lesson',
            'sectionable_type' => Lesson::class,
            'sectionable_id' => $lesson->id,
            'title' => $lesson->title,
            'order' => 1,
        ]);
    }
}
