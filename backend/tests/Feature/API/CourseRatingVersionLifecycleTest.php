<?php

declare(strict_types=1);

namespace Tests\Feature\API;

use App\Models\Course;
use App\Models\CourseRating;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class CourseRatingVersionLifecycleTest extends ApiTestCase
{
    public function test_http_rating_versions_survive_delete_restore_and_transport_retries(): void
    {
        $this->actingAs($this->user, 'api');
        $url = '/api/v1/courses/'.$this->courseId.'/rate';
        $this->postJson($url, ['rating' => 5, 'version' => 0])->assertForbidden();
        $this->postJson('/api/v1/course-codes/redeem', ['code' => 'TESTCODE'])->assertOk();
        $this->postJson($url, ['rating' => 5, 'version' => 0])->assertForbidden();
        $this->assertDatabaseCount('course_ratings', 0);
        DB::table('lesson_watch_evidence')->insert([
            'user_id' => $this->user->id, 'lesson_id' => 10, 'course_section_id' => $this->sectionId,
            'duration_seconds' => 900, 'verified_seconds' => 900, 'last_position_seconds' => 900,
            'last_heartbeat_at' => now(), 'completed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertDetails(0, null);
        $first = ['rating' => 4, 'comment' => 'تعليق أول', 'version' => 0, 'user_id' => 999999];
        foreach ([1, 2] as $attempt) {
            $this->postJson($url, $first)->assertOk()
                ->assertJsonPath('data.rating', 4)->assertJsonPath('data.version', 1)
                ->assertJsonPath('data.ratings_count', 1);
        }
        $rowId = DB::table('course_ratings')->value('id');
        self::assertSame((int) $this->user->id, (int) DB::table('course_ratings')->value('user_id'));
        $this->assertDetails(1, 4);
        $this->postJson($url, ['rating' => 5, 'comment' => 'تعديل', 'version' => 1])
            ->assertOk()->assertJsonPath('data.version', 2);
        $this->postJson($url, ['rating' => 2, 'version' => 1])
            ->assertStatus(409)->assertJsonPath('data.rating', 5)->assertJsonPath('data.version', 2);
        $this->assertDetails(2, 5);

        foreach ([1, 2] as $attempt) {
            $this->deleteJson($url, ['version' => 2])->assertOk()
                ->assertJsonPath('data.rating', null)->assertJsonPath('data.version', 3)
                ->assertJsonPath('data.ratings_count', 0)->assertJsonPath('data.average_rating', null);
        }
        $this->assertDetails(3, null);
        self::assertNotNull(DB::table('course_ratings')->value('deleted_at'));

        $restored = ['rating' => 3, 'comment' => 'تقييم مستعاد', 'version' => 3];
        foreach ([1, 2] as $attempt) {
            $this->postJson($url, $restored)->assertOk()
                ->assertJsonPath('data.rating', 3)->assertJsonPath('data.version', 4)
                ->assertJsonPath('data.ratings_count', 1);
        }
        $this->deleteJson($url, ['version' => 2])->assertStatus(409)
            ->assertJsonPath('data.rating', 3)->assertJsonPath('data.version', 4);
        $this->assertDetails(4, 3);
        self::assertSame(1, DB::table('course_ratings')->count());
        self::assertSame($rowId, DB::table('course_ratings')->value('id'));
        self::assertNull(DB::table('course_ratings')->value('deleted_at'));

        DB::table('course_enrollments')->where('user_id', $this->user->id)->update(['is_active' => false]);
        $this->assertDetails(4, 3);
        $this->getJson('/api/v1/courses/'.$this->courseId.'/details')->assertOk()
            ->assertJsonPath('data.rating_eligibility.can_rate', false)
            ->assertJsonMissingPath('data.pdfs');
        $this->postJson($url, ['version' => 4, 'rating' => 2])->assertForbidden();
        $this->deleteJson($url, ['version' => 4])->assertOk();
        $this->assertDetails(5, null);
    }

    public function test_rating_summary_agrees_after_save_and_on_catalogue_search_and_details(): void
    {
        $this->actingAs($this->user, 'api');
        $this->postJson('/api/v1/course-codes/redeem', ['code' => 'TESTCODE'])->assertOk();
        foreach ([4, 5, 1] as $index => $score) {
            $student = new User;
            $student->forceFill([
                'name_ar' => 'طالب', 'email' => "rating-summary-{$index}@example.test",
                'role' => 'client', 'active' => true,
            ])->save();
            $rating = new CourseRating;
            $rating->forceFill([
                'user_id' => $student->id, 'course_id' => $this->courseId,
                'rating' => $score, 'version' => 1,
            ])->save();
            if ($score === 1) {
                $rating->delete();
            }
        }
        DB::table('lesson_watch_evidence')->insert([
            'user_id' => $this->user->id, 'lesson_id' => 10, 'course_section_id' => $this->sectionId,
            'duration_seconds' => 900, 'verified_seconds' => 900, 'last_position_seconds' => 900,
            'last_heartbeat_at' => now(), 'completed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->postJson('/api/v1/courses/'.$this->courseId.'/rate', ['rating' => 5, 'version' => 0])
            ->assertOk()->assertJsonPath('data.average_rating', 4.7)->assertJsonPath('data.ratings_count', 3);
        $this->getJson('/api/v1/courses/'.$this->courseId.'/details')
            ->assertOk()->assertJsonPath('data.average_rating', 4.7)->assertJsonPath('data.ratings_count', 3);
        $course = Course::findOrFail($this->courseId);
        $query = urlencode($course->name_ar);
        $this->getJson('/api/v1/courses/list?search='.$query)
            ->assertOk()->assertJsonPath('data.courses.0.average_rating', 4.7)
            ->assertJsonPath('data.courses.0.ratings_count', 3);
        $this->getJson('/api/v1/search/courses?q='.$query)
            ->assertOk()->assertJsonPath('data.items.0.average_rating', 4.7)
            ->assertJsonPath('data.items.0.ratings_count', 3);
    }

    public function test_rendering_rating_summaries_does_not_query_the_database(): void
    {
        $unloaded = Course::findOrFail($this->courseId);
        $empty = Course::withCount('ratings')->withAvg('ratings', 'rating')->findOrFail($this->courseId);
        $rated = clone $empty;
        $rated->setAttribute('ratings_count', 3);
        $rated->setAttribute('ratings_avg_rating', 14 / 3);
        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            self::assertSame(['count' => 0, 'average' => null], $unloaded->loadedRatingSummary());
            self::assertSame(['count' => 0, 'average' => null], $empty->loadedRatingSummary());
            self::assertSame(['count' => 3, 'average' => 4.7], $rated->loadedRatingSummary());
            self::assertSame([], DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
        }
    }

    private function assertDetails(int $version, ?int $rating): void
    {
        $details = $this->getJson('/api/v1/courses/'.$this->courseId.'/details')
            ->assertOk()->assertJsonPath('data.rating_eligibility.version', $version);
        if ($rating === null) {
            $details->assertJsonPath('data.user_rating', null);
        } else {
            $details->assertJsonPath('data.user_rating.version', $version)
                ->assertJsonPath('data.user_rating.rating', $rating);
        }
    }
}
