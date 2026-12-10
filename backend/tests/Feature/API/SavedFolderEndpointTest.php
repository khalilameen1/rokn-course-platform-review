<?php

declare(strict_types=1);

namespace Tests\Feature\API;

use App\Models\Course;
use App\Models\Lesson;
use App\Models\User;
use App\Services\SavedFolderConsistencyService;
use Illuminate\Support\Facades\DB;

/**
 * Feature tests covering Saved Folders / Bookmarks API endpoints:
 * listing folders, creating folders, viewing folder items, saving/removing lessons, and deleting folders.
 */
class SavedFolderEndpointTest extends ApiTestCase
{
    public function test_picker_and_library_return_the_same_folders_in_creation_order(): void
    {
        $second = DB::table('saved_folders')->insertGetId([
            'user_id' => $this->user->id, 'name' => 'قائمة ثانية',
            'created_at' => now()->addMinute(), 'updated_at' => now()->addMinute(),
        ]);
        DB::table('saved_folders')->where('id', 1)->update(['updated_at' => now()->addHour()]);

        $this->actingAs($this->user, 'api');
        $folders = $this->getJson('/api/v1/saved-folders')->assertOk()->json('data');
        $picker = $this->getJson('/api/v1/saved-lessons/10/folders')->assertOk()->json('data.folders');
        self::assertSame([$second, 1], array_column($picker, 'id'));
        self::assertSame(array_column($folders, 'id'), array_column($picker, 'id'));
        self::assertSame([false, true], array_column($picker, 'contains_lesson'));
    }

    public function test_unknown_saved_lesson_duration_is_numeric_zero_in_both_lists(): void
    {
        DB::table('lessons')->where('id', 10)->update(['duration_minutes' => 0]);
        DB::table('lesson_media_states')->where('lesson_id', 10)->update(['duration_seconds' => 0]);

        foreach (['/api/v1/saved-lessons', '/api/v1/saved-folders/1/lessons'] as $endpoint) {
            $this->actingAs($this->user, 'api')->getJson($endpoint)
                ->assertOk()
                ->assertJsonPath('data.lessons.0.id', 10)
                ->assertJsonPath('data.lessons.0.duration_seconds', 0);
        }
    }

    public function test_saved_lesson_displays_duration_of_its_current_video(): void
    {
        DB::table('lessons')->where('id', 10)->update([
            'video_source_type' => 'bunny', 'bunny_video_id' => 'current-video',
        ]);
        DB::table('lesson_media_states')->updateOrInsert(['lesson_id' => 10], [
            'provider_media_id' => 'previous-video', 'status' => 'ready', 'duration_seconds' => 125,
        ]);
        $this->actingAs($this->user, 'api');
        foreach (['/api/v1/saved-lessons', '/api/v1/saved-folders/1/lessons'] as $endpoint) {
            $this->getJson($endpoint)->assertOk()
                ->assertJsonPath('data.lessons.0.duration_minutes', 15)
                ->assertJsonPath('data.lessons.0.duration_seconds', 900);
        }

        DB::table('lesson_media_states')->where('lesson_id', 10)->update([
            'provider_media_id' => 'current-video', 'status' => 'processing', 'duration_seconds' => 125,
        ]);
        $this->getJson('/api/v1/saved-lessons')->assertOk()
            ->assertJsonPath('data.lessons.0.duration_minutes', 3)
            ->assertJsonPath('data.lessons.0.duration_seconds', 125);
    }

    public function test_saved_course_covers_are_loaded_in_one_query_for_multiple_courses(): void
    {
        $originalCourse = Course::findOrFail($this->courseId);
        $originalLesson = Lesson::findOrFail(10);
        $originalSection = DB::table('course_sections')->where('id', $this->sectionId)->first();
        foreach ([1, 2] as $index) {
            $course = $originalCourse->replicate();
            $course->save();
            $lesson = $originalLesson->replicate();
            $lesson->forceFill(['list_id' => $course->id, 'course_id' => $course->id])->save();
            $section = (array) $originalSection;
            unset($section['id']);
            $section['course_id'] = $course->id;
            $section['sectionable_id'] = $lesson->id;
            DB::table('course_sections')->insert($section);
            DB::table('saved_folder_lessons')->insert([
                'saved_folder_id' => 1, 'lesson_id' => $lesson->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        DB::enableQueryLog();
        try {
            $this->actingAs($this->user, 'api')->getJson('/api/v1/saved-lessons')
                ->assertOk()->assertJsonCount(3, 'data.lessons');
            $photoQueries = collect(DB::getQueryLog())->filter(
                fn (array $query): bool => str_contains($query['query'], 'from "photos"')
            );
            self::assertCount(1, $photoQueries);
        } finally {
            DB::disableQueryLog();
        }
    }

    public function test_saved_lessons_requires_authentication(): void
    {
        $this->getJson('/api/v1/saved-lessons')->assertUnauthorized();
    }

    public function test_saved_lessons_is_distinct_paginated_and_only_exposes_owned_folder_memberships(): void
    {
        DB::table('saved_folders')->insert([
            ['id' => 2, 'user_id' => $this->user->id, 'name' => 'Watch next', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 3, 'user_id' => $this->user->id, 'name' => 'Review', 'created_at' => now(), 'updated_at' => now()],
        ]);

        $otherUser = User::query()->create([
            'name' => 'Other User',
            'email' => 'other-saved@rokn.test',
            'phone' => '01000000001',
            'password' => bcrypt('password'),
            'active' => true,
        ]);
        $otherFolderId = DB::table('saved_folders')->insertGetId([
            'user_id' => $otherUser->id,
            'name' => 'Must stay private',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('saved_folder_lessons')->where('lesson_id', 10)->delete();
        DB::table('saved_folder_lessons')->insert([
            ['saved_folder_id' => 2, 'lesson_id' => 10, 'created_at' => now()->subMinute(), 'updated_at' => now()->subMinute()],
            ['saved_folder_id' => 3, 'lesson_id' => 10, 'created_at' => now(), 'updated_at' => now()],
            ['saved_folder_id' => $otherFolderId, 'lesson_id' => 10, 'created_at' => now()->addMinute(), 'updated_at' => now()->addMinute()],
        ]);

        $response = $this->actingAs($this->user, 'api')
            ->getJson('/api/v1/saved-lessons?per_page=1')
            ->assertOk()
            ->assertJsonPath('data.pagination.current_page', 1)
            ->assertJsonPath('data.pagination.per_page', 1)
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonCount(1, 'data.lessons')
            ->assertJsonPath('data.lessons.0.id', 10)
            ->assertJsonCount(2, 'data.lessons.0.folder_memberships');

        $memberships = collect($response->json('data.lessons.0.folder_memberships'));
        self::assertSame([2, 3], $memberships->pluck('id')->sort()->values()->all());
        self::assertFalse($memberships->contains('name', 'Must stay private'));
        self::assertNotEmpty($response->json('data.lessons.0.saved_at'));
    }

    public function test_saved_lessons_rejects_unbounded_page_sizes(): void
    {
        $this->actingAs($this->user, 'api')
            ->getJson('/api/v1/saved-lessons?per_page=51')
            ->assertUnprocessable();
    }

    public function test_saved_lesson_state_preserves_numeric_lesson_ids(): void
    {
        $this->actingAs($this->user, 'api')
            ->getJson('/api/v1/saved-lessons/state?lesson_ids[]=10')
            ->assertOk()
            ->assertJson([
                'status' => 200,
                'success' => true,
                'message' => 'تم تحميل حالة الحفظ',
                'data' => ['saved_lesson_ids' => [10]],
            ]);
    }

    public function test_can_list_saved_folders(): void
    {
        $this->actingAs($this->user, 'api')
            ->getJson('/api/v1/saved-folders')
            ->assertOk()
            ->assertJsonPath('status', 200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.0.id', 1)
            ->assertJsonPath('data.0.image', asset('courses/test-course.jpg'))
            ->assertJsonPath('data.0.lessons_count', 1);
    }

    public function test_saved_folder_uses_the_newest_saved_lesson_image(): void
    {
        DB::table('lessons')->where('id', 10)->update(['image' => 'lesson-cover.jpg']);
        $this->actingAs($this->user, 'api')
            ->getJson('/api/v1/saved-folders')
            ->assertOk()
            ->assertJsonPath('data.0.image', url('lesson-cover.jpg'))
            ->assertJsonPath('data.0.lessons_count', 1);

        $newer = DB::table('lessons')->where('id', 10)->first();
        DB::table('lessons')->insert(array_merge((array) $newer, [
            'id' => 11, 'title' => 'Lesson 11', 'image' => 'newest-cover.jpg',
        ]));
        $section = DB::table('course_sections')->where('id', $this->sectionId)->first();
        DB::table('course_sections')->insert(array_merge((array) $section, [
            'id' => null, 'sectionable_id' => 11, 'order' => 2, 'sort_order' => 2,
        ]));
        DB::table('saved_folder_lessons')->insert([
            'saved_folder_id' => 1, 'lesson_id' => 11,
            'created_at' => now()->addMinute(), 'updated_at' => now()->addMinute(),
        ]);

        $this->actingAs($this->user, 'api')
            ->getJson('/api/v1/saved-folders')
            ->assertOk()
            ->assertJsonPath('data.0.image', url('newest-cover.jpg'))
            ->assertJsonPath('data.0.lessons_count', 2);
    }

    public function test_can_create_saved_folder(): void
    {
        $response = $this->actingAs($this->user, 'api')->postJson('/api/v1/saved-folders', [
            'name' => 'My Bookmark Folder',
        ]);
        $this->assertNotEquals(404, $response->status());
    }

    public function test_folder_names_are_validated_after_cleaning_and_the_default_label_reuses_its_folder(): void
    {
        $this->actingAs($this->user, 'api');
        $this->postJson('/api/v1/saved-folders', ['name' => "\u{200F}\u{200E}"])->assertUnprocessable();
        $first = $this->postJson('/api/v1/saved-folders', ['name' => 'المشاهدة لاحقًا']);
        $id = $first->json('data.id');
        self::assertNotNull($id);
        $this->postJson('/api/v1/saved-folders', ['name' => 'للمشاهدة لاحقًا'])
            ->assertOk()->assertJsonPath('data.id', $id);
        $this->deleteJson('/api/v1/saved-folders/abc')->assertNotFound();
    }

    public function test_folder_name_limit_counts_unicode_code_points(): void
    {
        $this->actingAs($this->user, 'api');
        $lastAllowed = str_repeat('م', 60);
        $this->postJson('/api/v1/saved-folders', ['name' => $lastAllowed])
            ->assertCreated()->assertJsonPath('data.name', $lastAllowed);
        $this->postJson('/api/v1/saved-folders', ['name' => $lastAllowed.'م'])
            ->assertUnprocessable()->assertJsonStructure(['errors' => ['name']]);
    }

    public function test_legacy_blank_folder_repair_uses_the_readable_folder_name(): void
    {
        $folderId = DB::table('saved_folders')->insertGetId([
            'user_id' => $this->user->id,
            'name' => '',
            'normalized_name' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->actingAs($this->user, 'api')->getJson('/api/v1/saved-folders')
            ->assertOk()->assertJsonFragment(['id' => $folderId, 'name' => 'قائمة محفوظة']);

        app(SavedFolderConsistencyService::class)->repairLegacyFolders(50);

        $this->assertDatabaseHas('saved_folders', [
            'id' => $folderId,
            'name' => 'قائمة محفوظة',
            'normalized_name' => 'قائمة محفوظة',
        ]);
    }

    public function test_existing_folder_returns_its_visible_count_on_retry_or_name_match(): void
    {
        $this->actingAs($this->user, 'api');
        $input = ['name' => 'Reels', 'client_request_id' => '11111111-1111-4111-8111-111111111112'];
        $id = $this->postJson('/api/v1/saved-folders', $input)->assertCreated()->json('data.id');
        DB::table('saved_folder_lessons')->insert([
            'saved_folder_id' => $id, 'lesson_id' => 10, 'created_at' => now(), 'updated_at' => now(),
        ]);

        foreach ([$input, ['name' => 'Reels']] as $request) {
            $this->postJson('/api/v1/saved-folders', $request)->assertOk()
                ->assertJsonPath('data.id', $id)->assertJsonPath('data.lessons_count', 1);
        }
    }

    public function test_visually_identical_unicode_folder_names_do_not_create_duplicates(): void
    {
        $this->actingAs($this->user, 'api')->postJson('/api/v1/saved-folders', [
            'name' => '  خطتي   القادمة  ',
        ])->assertCreated();

        $this->actingAs($this->user, 'api')->postJson('/api/v1/saved-folders', [
            'name' => "خ\u{200F}طتي القادمة",
        ])->assertOk()
            ->assertJsonPath('message', 'المجلد موجود بالفعل');

        self::assertSame(1, DB::table('saved_folders')
            ->where('user_id', $this->user->id)
            ->where('normalized_name', 'خطتي القادمة')
            ->count());
    }

    public function test_can_view_saved_folder_items(): void
    {
        $this->actingAs($this->user, 'api')
            ->getJson('/api/v1/saved-folders/1')
            ->assertOk()
            ->assertJsonPath('data.lessons.0.id', 10)
            ->assertJsonPath('data.lessons.0.duration_minutes', 15);

        $this->actingAs($this->user, 'api')
            ->getJson('/api/v1/saved-folders/1/lessons')
            ->assertOk()
            ->assertJsonPath('data.folder.id', 1)
            ->assertJsonPath('data.pagination.current_page', 1)
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.lessons.0.id', 10)
            ->assertJsonMissingPath('data.lessons.0.folder_memberships')
            ->assertJsonPath('data.lessons.0.duration_minutes', 15);
    }

    public function test_folder_page_beyond_the_current_end_is_an_empty_success(): void
    {
        // A loaded first page can lose its next page after a removal. Laravel
        // retains the requested page number; the client must stop pagination.
        $this->actingAs($this->user, 'api')
            ->getJson('/api/v1/saved-folders/1/lessons?per_page=1&page=2')
            ->assertOk()
            ->assertJsonPath('data.folder.id', 1)
            ->assertJsonPath('data.pagination.current_page', 2)
            ->assertJsonPath('data.pagination.last_page', 1)
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonCount(0, 'data.lessons');
    }

    public function test_can_save_lesson_to_folder(): void
    {
        DB::table('course_enrollments')->insert([
            'user_id' => $this->user->id,
            'course_id' => $this->courseId,
            'is_active' => true,
            'enrolled_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($this->user, 'api')
            ->postJson('/api/v1/saved-folders/1/lessons', ['lesson_id' => 10])
            ->assertOk()
            ->assertJsonPath('data.is_saved', true);

        $this->actingAs($this->user, 'api')
            ->postJson('/api/v1/saved-folders/1/lessons', ['lesson_id' => 10])
            ->assertOk()
            ->assertJsonPath('data.already_saved', true);

        self::assertSame(1, DB::table('saved_folder_lessons')
            ->where('saved_folder_id', 1)
            ->where('lesson_id', 10)
            ->count());
    }

    public function test_save_reports_the_folder_as_unavailable_when_the_lesson_is_still_published(): void
    {
        $this->actingAs($this->user, 'api')
            ->postJson('/api/v1/saved-folders/999/lessons', ['lesson_id' => 10])
            ->assertNotFound()
            ->assertJsonPath('code', 'folder_unavailable');
        $this->assertDatabaseMissing('saved_folder_lessons', ['saved_folder_id' => 999]);
    }

    public function test_can_remove_lesson_from_folder(): void
    {
        $this->actingAs($this->user, 'api')
            ->deleteJson('/api/v1/saved-folders/999/lessons/10')
            ->assertOk()
            ->assertJsonPath('data.already_removed', true)
            ->assertJsonPath('data.still_saved', true);

        $this->actingAs($this->user, 'api')
            ->deleteJson('/api/v1/saved-folders/1/lessons/10')
            ->assertOk()
            ->assertJsonPath('data.already_removed', false);

        $this->actingAs($this->user, 'api')
            ->deleteJson('/api/v1/saved-folders/1/lessons/10')
            ->assertOk()
            ->assertJsonPath('data.already_removed', true);

        $this->actingAs($this->user, 'api')
            ->deleteJson('/api/v1/saved-folders/999/lessons/10')
            ->assertOk()
            ->assertJsonPath('data.already_removed', true)
            ->assertJsonPath('data.still_saved', false);
    }

    public function test_removing_from_one_folder_keeps_the_other_membership(): void
    {
        $secondFolder = DB::table('saved_folders')->insertGetId([
            'user_id' => $this->user->id,
            'name' => 'الثاني',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('saved_folder_lessons')->insert([
            'saved_folder_id' => $secondFolder,
            'lesson_id' => 10,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($this->user, 'api')
            ->deleteJson('/api/v1/saved-folders/1/lessons/10')
            ->assertOk()
            ->assertJsonPath('data.already_removed', false)
            ->assertJsonPath('data.still_saved', true);
        $this->actingAs($this->user, 'api')
            ->deleteJson('/api/v1/saved-folders/'.$secondFolder.'/lessons/10')
            ->assertOk()
            ->assertJsonPath('data.still_saved', false);
        DB::table('saved_folder_lessons')->insert([
            'saved_folder_id' => $secondFolder, 'lesson_id' => 10, 'created_at' => now(), 'updated_at' => now(),
        ]);

        self::assertFalse(DB::table('saved_folder_lessons')
            ->where('saved_folder_id', 1)
            ->where('lesson_id', 10)
            ->exists());
        self::assertTrue(DB::table('saved_folder_lessons')
            ->where('saved_folder_id', $secondFolder)
            ->where('lesson_id', 10)
            ->exists());
    }

    public function test_removing_a_lesson_everywhere_is_repeatable_and_preserves_another_learners_copy(): void
    {
        $other = User::query()->create([
            'name' => 'Second learner', 'email' => 'saved-peer@rokn.test',
            'phone' => '01000000002', 'password' => bcrypt('password'), 'active' => true,
        ]);
        foreach ([$this->user, $other] as $owner) {
            $folder = DB::table('saved_folders')->insertGetId([
                'user_id' => $owner->id, 'name' => 'مشاريع', 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('saved_folder_lessons')->insert([
                'saved_folder_id' => $folder, 'lesson_id' => 10, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $this->actingAs($this->user, 'api');
        foreach ([2, 0] as $expected) {
            $this->deleteJson('/api/v1/saved-lessons/10')->assertOk()
                ->assertJsonPath('data.removed_memberships', $expected);
            $this->getJson('/api/v1/saved-lessons/state?lesson_ids[]=10')
                ->assertOk()->assertJsonCount(0, 'data.saved_lesson_ids');
        }
        $this->actingAs($other, 'api')->getJson('/api/v1/saved-lessons/state?lesson_ids[]=10')
            ->assertOk()->assertJsonPath('data.saved_lesson_ids', [10]);
    }

    public function test_can_delete_saved_folder(): void
    {
        $this->actingAs($this->user, 'api')->deleteJson('/api/v1/saved-folders/1')
            ->assertOk()->assertJsonPath('data.already_deleted', false);
        $this->deleteJson('/api/v1/saved-folders/1')
            ->assertOk()->assertJsonPath('data.already_deleted', true);
        $this->assertDatabaseMissing('saved_folders', ['id' => 1, 'user_id' => $this->user->id]);
    }
}
