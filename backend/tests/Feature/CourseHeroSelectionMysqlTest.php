<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Services\CourseHeroSelectionService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class CourseHeroSelectionMysqlTest extends TestCase
{
    public function test_an_older_editor_snapshot_sees_the_hero_selected_by_another_editor(): void
    {
        if (! filter_var(env('ROKN_REQUIRE_MYSQL_CONTRACT_TEST'), FILTER_VALIDATE_BOOL)) {
            self::markTestSkipped('This snapshot contract requires MySQL.');
        }

        $reader = DB::connection();
        self::assertSame('testing', app()->environment());
        self::assertSame('mysql', $reader->getDriverName());
        self::assertMatchesRegularExpression('/(?:^|_)test(?:_|$)/i', $reader->getDatabaseName());

        $writerName = 'independent_hero_editor';
        config(['database.connections.'.$writerName => $reader->getConfig()]);
        $writer = DB::connection($writerName);
        $eligible = ['is_catalog_visible' => true, 'is_coming_soon' => false, 'authoring_version' => 1];
        $first = Course::query()->create($eligible);
        $second = Course::query()->create($eligible);

        try {
            $reader->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $reader->beginTransaction();
            self::assertFalse((bool) $reader->table('courses')->where('id', $first->id)->value('is_main_course'));
            $writer->table('courses')->where('id', $first->id)->update(['is_main_course' => true]);

            app(CourseHeroSelectionService::class)->synchronize($second, 1, true);

            // A locking read checks the actual flags despite the older snapshot.
            $heroes = $reader->table('courses')->whereIn('id', [$first->id, $second->id])
                ->where('is_main_course', true)->lockForUpdate()->pluck('id')->all();
            self::assertSame([$second->id], $heroes);
        } finally {
            if ($reader->transactionLevel() > 0) {
                $reader->rollBack();
            }
            DB::purge($writerName);
            $reader->table('courses')->whereIn('id', [$first->id, $second->id])->delete();
        }
    }
}
