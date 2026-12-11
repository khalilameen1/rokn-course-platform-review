<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\RateLimitObservabilityService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class RateLimitObservabilityTest extends TestCase
{
    public function test_hits_are_aggregated_by_route_and_minute_without_replacing_first_request_metadata(): void
    {
        $migration = require database_path('migrations/2026_09_01_000052_create_rate_limit_events.php');
        $migration->up();
        $this->freezeSecond();
        $service = app(RateLimitObservabilityService::class);

        $first = Request::create('/api/example', 'GET');
        $repeat = Request::create('/api/example', 'POST');
        $repeat->headers->set('Authorization', 'Bearer test-token');
        $service->record($first, 'bucket', 5);
        $service->record($repeat, 'bucket', 8);
        $service->record(Request::create('/api/another'), 'bucket', 4);
        $this->travel(1)->minute();
        $service->record($first, 'bucket', 6);

        $events = DB::table('rate_limit_events')->orderBy('id')->get();
        self::assertCount(3, $events);
        self::assertSame(2, (int) $events[0]->hit_count);
        self::assertSame(8, (int) $events[0]->retry_after_seconds);
        self::assertSame('GET', $events[0]->method);
        self::assertSame('ip', $events[0]->actor_type);
        self::assertSame(1, (int) $events[1]->hit_count);
        self::assertSame(1, (int) $events[2]->hit_count);
    }
}
