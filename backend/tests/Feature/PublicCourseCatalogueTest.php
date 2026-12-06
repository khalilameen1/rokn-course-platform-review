<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\Support\LearningPlatformTestCase;

final class PublicCourseCatalogueTest extends LearningPlatformTestCase
{
    public function test_zero_is_a_search_term(): void
    {
        $course = $this->course(['name_ar' => 'تصميم 0', 'is_coming_soon' => true, 'is_catalog_visible' => true]);
        $this->course(['name_ar' => 'تصوير', 'is_coming_soon' => true, 'is_catalog_visible' => true]);

        $response = $this->getJson('/api/v1/courses/list?search=0')->assertOk();

        self::assertEquals([$course->id], array_column($response->json('data.courses'), 'id'));
    }

    public function test_guest_catalogue_is_real_and_bounded(): void
    {
        $classificationId = DB::table('classifications')->insertGetId([
            'name_ar' => 'الأكثر مشاهدة',
            'name_en' => 'Most watched',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        for ($index = 1; $index <= 16; $index++) {
            $course = $this->course(['name_ar' => 'كورس '.$index, 'is_main_course' => $index === 1]);
            DB::table('classification_course')->insert([
                'classification_id' => $classificationId,
                'course_id' => $course->id,
            ]);
            DB::table('course_sections')->insert([
                'course_id' => $course->id,
                'sectionable_type' => null,
                'sectionable_id' => null,
                'section_type' => 'project',
                'title_ar' => 'مشروع',
                'order' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $response = $this->withHeader('Accept-Language', 'ar')
            ->getJson('/api/v1/courses/list?per_page=15')
            ->assertOk()
            ->assertJsonPath('success', true);

        self::assertCount(15, $response->json('data.courses'));
    }

    public function test_public_course_list_includes_published_and_announced_coming_soon_only(): void
    {
        $published = $this->course(['name_ar' => 'منشور']);
        DB::table('course_sections')->insert([
            'course_id' => $published->id,
            'section_type' => 'project',
            'title' => 'مشروع',
            'title_ar' => 'مشروع',
            'order' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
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
}
