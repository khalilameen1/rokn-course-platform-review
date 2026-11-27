<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\CourseCompleted;
use App\Http\Requests\Admin\CourseRequest;
use App\Listeners\AwardLevelBadge;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Tests\Support\LearningPlatformTestCase;

final class CourseLevelBadgeTest extends LearningPlatformTestCase
{
    public function test_badge_course_requires_an_existing_level(): void
    {
        $rules = (new CourseRequest)->rules();
        $missing = Validator::make([
            'name_ar' => 'كورس شارات',
            'awards_badge' => 1,
            'badge_track' => 'professional',
            'certificate_text_template_key' => 'completion',
        ], $rules);
        self::assertTrue($missing->errors()->has('level_id'));

        $invalid = Validator::make([
            'name_ar' => 'كورس شارات',
            'awards_badge' => 1,
            'badge_track' => 'professional',
            'level_id' => 999999,
            'certificate_text_template_key' => 'completion',
        ], $rules);
        self::assertTrue($invalid->errors()->has('level_id'));

        $levelId = DB::table('levels')->insertGetId([
            'name_ar' => 'مبتدئ',
            'name_en' => 'Beginner',
            'order' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $valid = Validator::make([
            'name_ar' => 'كورس شارات',
            'awards_badge' => 1,
            'badge_track' => 'professional',
            'level_id' => $levelId,
            'certificate_text_template_key' => 'completion',
        ], $rules);
        self::assertFalse($valid->fails());
    }

    public function test_same_level_can_be_awarded_once_per_course_without_silent_duplicates(): void
    {
        $user = $this->user();
        $levelId = DB::table('levels')->insertGetId([
            'name_ar' => 'Junior',
            'name_en' => 'Junior',
            'order' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $first = $this->course(['level_id' => $levelId, 'awards_badge' => true, 'badge_track' => 'freelance']);
        $second = $this->course(['level_id' => $levelId, 'awards_badge' => true, 'badge_track' => 'professional']);
        $listener = new AwardLevelBadge;

        $listener->handle(new CourseCompleted($user, $first));
        $listener->handle(new CourseCompleted($user, $first));
        $listener->handle(new CourseCompleted($user, $second));

        self::assertSame(2, DB::table('user_level')->where('user_id', $user->id)->count());
        $this->assertDatabaseHas('user_level', ['user_id' => $user->id, 'course_id' => $first->id]);
        $this->assertDatabaseHas('user_level', ['user_id' => $user->id, 'course_id' => $second->id]);
    }

    public function test_badges_are_never_inferred_without_the_explicit_course_policy(): void
    {
        $user = $this->user();
        $levelId = DB::table('levels')->insertGetId([
            'name_ar' => 'متقدم',
            'name_en' => 'Advanced',
            'order' => 2,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $disabled = $this->course([
            'name_ar' => 'كورس نظري بلا درع',
            'level_id' => $levelId,
            'awards_badge' => false,
            'badge_track' => 'professional',
        ]);
        $missingTrack = $this->course([
            'name_ar' => 'كورس بلا مسار مهني',
            'level_id' => $levelId,
            'awards_badge' => true,
            'badge_track' => null,
        ]);
        $listener = new AwardLevelBadge;

        $listener->handle(new CourseCompleted($user, $disabled));
        $listener->handle(new CourseCompleted($user, $missingTrack));

        self::assertSame(0, DB::table('user_level')->where('user_id', $user->id)->count());
    }
}
