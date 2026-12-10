<?php

declare(strict_types=1);

namespace Tests\Feature\API;

use App\Models\CourseAuthoringRevision;
use App\Models\Lesson;
use App\Models\SavedFolder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

final class SavedLessonRevisionAcknowledgementTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DB::table('saved_folder_lessons')->delete();
    }

    private function publishReplacement(): void
    {
        // A retained lesson and the surviving published clone share learner
        // state, while the currently mounted mobile reel still requests 10.
        $replacement = (array) DB::table('lessons')->where('id', 10)->first();
        $replacement['id'] = 20;
        DB::table('lessons')->insert($replacement);
        DB::table('course_sections')->where('id', $this->sectionId)->update([
            'sectionable_id' => 20,
        ]);
        $revisionId = DB::table('course_authoring_revisions')->insertGetId([
            'canonical_course_id' => $this->courseId,
            'revision_course_id' => $this->courseId,
            'base_authoring_version' => 1,
            'published_authoring_version' => 2,
            'status' => CourseAuthoringRevision::ARCHIVED,
            'clone_key' => '11111111-1111-4111-8111-111111111111',
            'published_at' => now(),
        ]);
        DB::table('course_authoring_revision_entities')->insert([
            'course_authoring_revision_id' => $revisionId,
            'entity_type' => Lesson::class,
            'source_entity_id' => 10,
            'revision_entity_id' => 20,
            'survives_publish' => true,
            'carries_learner_state' => true,
            'learner_root_entity_id' => 10,
        ]);
    }

    public function test_library_reads_show_the_published_lesson_without_rewriting_any_membership(): void
    {
        $this->publishReplacement();
        DB::table('lessons')->where('id', 20)->update(['image' => 'published-cover.jpg']);
        $second = DB::table('saved_folders')->insertGetId([
            'name' => 'Another folder', 'user_id' => $this->user->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ([[1, 10], [$second, 10], [$second, 20]] as [$folder, $lesson]) {
            DB::table('saved_folder_lessons')->insert([
                'saved_folder_id' => $folder, 'lesson_id' => $lesson, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $snapshot = fn () => DB::table('saved_folder_lessons')->orderBy('id')->get()->toJson();
        $before = $snapshot();
        $this->actingAs($this->user, 'api');
        DB::enableQueryLog();
        try {
            $page = $this->getJson('/api/v1/saved-lessons?per_page=1')->assertOk()
                ->assertJsonPath('data.pagination.total', 1)->assertJsonPath('data.lessons.0.id', 20);
            self::assertEqualsCanonicalizing([1, $second], array_column($page->json('data.lessons.0.folder_memberships'), 'id'));
            $folders = $this->getJson('/api/v1/saved-folders')->assertOk()->json('data');
            self::assertEqualsCanonicalizing([1, 1], array_column($folders, 'lessons_count'));
            self::assertSame([url('published-cover.jpg'), url('published-cover.jpg')], array_column($folders, 'image'));
            $picker = $this->getJson('/api/v1/saved-lessons/20/folders')->assertOk()->json('data.folders');
            self::assertSame([true, true], array_column($picker, 'contains_lesson'));
            self::assertSame([1, 1], array_column($picker, 'lessons_count'));
            foreach ([1, $second] as $folder) {
                $this->getJson("/api/v1/saved-folders/$folder")->assertOk()
                    ->assertJsonPath('data.lessons_count', 1)->assertJsonPath('data.lessons.0.id', 20);
                $this->getJson("/api/v1/saved-folders/$folder/lessons?per_page=1")->assertOk()
                    ->assertJsonPath('data.pagination.total', 1)->assertJsonPath('data.lessons.0.id', 20);
            }
            $this->getJson('/api/v1/saved-lessons/state?lesson_ids[]=10&lesson_ids[]=20')->assertOk()
                ->assertJsonPath('data.saved_lesson_ids', [10, 20]);
            self::assertSame($before, $snapshot());
            foreach (DB::getQueryLog() as $entry) {
                if (str_contains($entry['query'], 'saved_folder_lessons')) {
                    self::assertDoesNotMatchRegularExpression('/^\s*(insert|update|delete|replace)\b/i', $entry['query']);
                }
            }
        } finally {
            DB::disableQueryLog();
        }

        $this->deleteJson('/api/v1/saved-folders/1/lessons/20')->assertOk()->assertJsonPath('data.still_saved', true);
        $this->assertDatabaseMissing('saved_folder_lessons', ['saved_folder_id' => 1]);
    }

    public function test_historical_reel_save_acknowledges_requested_identity_after_committing_current_membership(): void
    {
        $this->travelTo(Carbon::parse('2026-09-09T00:00:00+00:00'));
        $this->publishReplacement();

        $response = $this->actingAs($this->user, 'api')
            ->postJson('/api/v1/saved-folders/1/lessons', ['lesson_id' => 10])
            ->assertOk();

        // Prove the mutation really succeeded before asserting the client ACK.
        $this->assertDatabaseHas('saved_folder_lessons', [
            'saved_folder_id' => 1, 'lesson_id' => 20,
        ]);
        $this->assertDatabaseMissing('saved_folder_lessons', [
            'saved_folder_id' => 1, 'lesson_id' => 10,
        ]);
        $response->assertExactJson(json_decode(file_get_contents(
            base_path('../mobile/__tests__/fixtures/savedLessonRevisionAcknowledgement.json')
        ), true, 512, JSON_THROW_ON_ERROR));
        $response->assertJsonPath('data.is_saved', true)
            ->assertJsonPath('data.folder_id', 1)
            ->assertJsonPath('data.lesson_id', 10);

        $this->postJson('/api/v1/saved-folders/1/lessons', ['lesson_id' => 10])
            ->assertOk()
            ->assertJsonPath('data.lesson_id', 10)
            ->assertJsonPath('data.already_saved', true);
        self::assertSame(1, DB::table('saved_folder_lessons')->where('lesson_id', 20)->count());

        // The open historical reel retains its bookmark, while reopening the
        // saved library uses the actual published lesson and only one row.
        $this->getJson('/api/v1/saved-lessons/state?lesson_ids[]=10&lesson_ids[]=20')
            ->assertOk()
            ->assertJsonPath('data.saved_lesson_ids', [10, 20]);
        $this->getJson('/api/v1/saved-folders/1/lessons')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.lessons.0.id', 20);
        $this->deleteJson('/api/v1/saved-folders/1/lessons/10')->assertOk();
        $this->assertDatabaseCount('saved_folder_lessons', 0);
    }

    public function test_current_reel_save_and_historical_retry_share_one_membership(): void
    {
        $this->publishReplacement();

        $this->actingAs($this->user, 'api')
            ->postJson('/api/v1/saved-folders/1/lessons', ['lesson_id' => 20])
            ->assertOk()
            ->assertJsonPath('data.lesson_id', 20)
            ->assertJsonPath('data.already_saved', false);
        $this->postJson('/api/v1/saved-folders/1/lessons', ['lesson_id' => 10])
            ->assertOk()
            ->assertJsonPath('data.lesson_id', 10)
            ->assertJsonPath('data.already_saved', true);
        $this->assertDatabaseCount('saved_folder_lessons', 1);
        $this->assertDatabaseHas('saved_folder_lessons', ['saved_folder_id' => 1, 'lesson_id' => 20]);
    }

    public function test_retrying_a_saved_lesson_after_publication_keeps_its_saved_date_and_folder_cover(): void
    {
        $this->travelTo(Carbon::parse('2026-09-10T12:00:00+00:00'));
        $this->publishReplacement();

        $other = (array) DB::table('lessons')->where('id', 20)->first();
        $other['id'] = 30;
        $other['image'] = 'latest-cover.jpg';
        DB::table('lessons')->insert($other);
        $section = (array) DB::table('course_sections')->where('id', $this->sectionId)->first();
        unset($section['id']);
        $section['sectionable_id'] = 30;
        DB::table('course_sections')->insert($section);
        DB::table('lessons')->where('id', 20)->update(['image' => 'replacement-cover.jpg']);

        $firstSavedAt = now()->subDays(2);
        $historicalMembership = DB::table('saved_folder_lessons')->insertGetId([
            'saved_folder_id' => 1, 'lesson_id' => 10,
            'created_at' => $firstSavedAt, 'updated_at' => $firstSavedAt,
        ]);
        DB::table('saved_folder_lessons')->insert([
            'saved_folder_id' => 1, 'lesson_id' => 30,
            'created_at' => now()->subDay(), 'updated_at' => now()->subDay(),
        ]);

        $this->actingAs($this->user, 'api')->getJson('/api/v1/saved-folders')
            ->assertOk()->assertJsonPath('data.0.image', url('latest-cover.jpg'));
        $this->postJson('/api/v1/saved-folders/1/lessons', ['lesson_id' => 10])
            ->assertOk()->assertJsonPath('data.already_saved', true);
        $this->getJson('/api/v1/saved-folders')
            ->assertOk()->assertJsonPath('data.0.image', url('latest-cover.jpg'));
        $this->getJson('/api/v1/saved-folders/1/lessons')
            ->assertOk()->assertJsonPath('data.lessons.0.id', 30)
            ->assertJsonPath('data.lessons.1.id', 20);
        $this->assertDatabaseHas('saved_folder_lessons', [
            'id' => $historicalMembership, 'saved_folder_id' => 1, 'lesson_id' => 20,
            'created_at' => $firstSavedAt->toDateTimeString(),
        ]);
        $this->assertDatabaseCount('saved_folder_lessons', 2);
    }

    #[DataProvider('membershipDeliveryOrders')]
    public function test_publication_keeps_replayed_membership_commands_in_sync_with_both_readers(array $delivery): void
    {
        $this->actingAs($this->user, 'api');
        $this->postJson('/api/v1/saved-folders/1/lessons', ['lesson_id' => 10])->assertOk()
            ->assertJsonPath('data.already_saved', false);
        $second = DB::table('saved_folders')->insertGetId([
            'name' => 'Other folder', 'user_id' => $this->user->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->publishReplacement();

        $membership = [1 => true, $second => false];
        foreach ($delivery as $command) {
            if ($command === 'save') {
                $this->postJson("/api/v1/saved-folders/$second/lessons", ['lesson_id' => 20])->assertOk()
                    ->assertJsonPath('data.already_saved', false);
                $this->postJson("/api/v1/saved-folders/$second/lessons", ['lesson_id' => 10])->assertOk()
                    ->assertJsonPath('data.already_saved', true);
                $membership[$second] = true;
            } elseif ($command === 'remove_folder') {
                $this->deleteJson('/api/v1/saved-folders/1/lessons/10')->assertOk()
                    ->assertJsonPath('data.already_removed', ! $membership[1])
                    ->assertJsonPath('data.still_saved', $membership[$second]);
                $this->deleteJson('/api/v1/saved-folders/1/lessons/20')->assertOk()
                    ->assertJsonPath('data.already_removed', true)
                    ->assertJsonPath('data.still_saved', $membership[$second]);
                $membership[1] = false;
            } else {
                $this->deleteJson('/api/v1/saved-lessons/20')->assertOk()
                    ->assertJsonPath('data.removed_memberships', count(array_filter($membership)));
                $this->deleteJson('/api/v1/saved-lessons/10')->assertOk()
                    ->assertJsonPath('data.removed_memberships', 0);
                $membership = [1 => false, $second => false];
            }

            $expectedFolderIds = array_keys(array_filter($membership));
            $this->getJson('/api/v1/saved-lessons/state?lesson_ids[]=10&lesson_ids[]=20')
                ->assertOk()->assertJsonPath('data.saved_lesson_ids', $expectedFolderIds ? [10, 20] : []);
            $picker = $this->getJson('/api/v1/saved-lessons/10/folders')->assertOk()->json('data.folders');
            $visibleMembership = array_column($picker, 'contains_lesson', 'id');
            ksort($visibleMembership);
            self::assertSame($membership, $visibleMembership);

            $library = $this->getJson('/api/v1/saved-lessons')->assertOk()
                ->assertJsonCount($expectedFolderIds ? 1 : 0, 'data.lessons');
            if ($expectedFolderIds) {
                $library->assertJsonPath('data.lessons.0.id', 20);
                self::assertEqualsCanonicalizing(
                    $expectedFolderIds, array_column($library->json('data.lessons.0.folder_memberships'), 'id')
                );
            }
        }
    }

    /** @return iterable<string, array{list<string>}> */
    public static function membershipDeliveryOrders(): iterable
    {
        $commands = ['save', 'remove_folder', 'remove_everywhere'];
        foreach ($commands as $first) {
            foreach (array_diff($commands, [$first]) as $second) {
                $last = array_values(array_diff($commands, [$first, $second]))[0];

                yield "$first, $second, $last" => [[$first, $second, $last]];
            }
        }
    }

    public function test_nonexistent_lesson_does_not_become_a_successful_alias(): void
    {
        $this->publishReplacement();

        $this->actingAs($this->user, 'api')
            ->postJson('/api/v1/saved-folders/1/lessons', ['lesson_id' => 999])
            ->assertUnprocessable()
            ->assertJsonPath('data', null);
        $this->assertDatabaseCount('saved_folder_lessons', 0);
    }

    public function test_save_uses_the_current_learning_graph_after_acquiring_the_folder(): void
    {
        $this->publishReplacement();
        $unpublished = false;
        SavedFolder::retrieved(function (SavedFolder $folder) use (&$unpublished): void {
            if (! $unpublished && (int) $folder->id === 1) {
                $unpublished = true;
                DB::table('courses')->where('id', $this->courseId)->update(['is_coming_soon' => true]);
            }
        });

        $this->actingAs($this->user, 'api')
            ->postJson('/api/v1/saved-folders/1/lessons', ['lesson_id' => 10])
            ->assertNotFound()
            ->assertJsonPath('code', 'lesson_unavailable');
        self::assertTrue($unpublished);
        $this->assertDatabaseCount('saved_folder_lessons', 0);
        $this->getJson('/api/v1/saved-lessons/10/folders')->assertNotFound();
    }

    public function test_historical_identity_does_not_bypass_current_lesson_access(): void
    {
        $this->publishReplacement();
        DB::table('lessons')->where('id', 20)->update(['is_opened' => false]);

        $this->actingAs($this->user, 'api')
            ->postJson('/api/v1/saved-folders/1/lessons', ['lesson_id' => 10])
            ->assertForbidden()
            ->assertJsonPath('data', null);
        $this->assertDatabaseCount('saved_folder_lessons', 0);
    }
}
