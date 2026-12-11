<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\InstallationId;
use App\Support\DatabaseCapabilities;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class RateLimitObservabilityService
{
    public function record(Request $request, string $bucketKey, int $retryAfter): void
    {
        if (! DatabaseCapabilities::hasTable('rate_limit_events')) {
            return;
        }

        $now = now();
        $window = $now->copy()->startOfMinute();
        $actorType = $request->user()
            ? 'user'
            : (trim((string) $request->bearerToken()) !== ''
                ? 'token'
                : (InstallationId::fromRequest($request) !== null ? 'installation' : 'ip'));
        $route = (string) ($request->route()?->getName() ?: $request->path());
        $identity = [
            'bucket_key_hash' => hash('sha256', $bucketKey),
            'route_name' => mb_substr($route, 0, 190),
            'window_started_at' => $window,
        ];

        $table = DB::table('rate_limit_events');
        $hits = $table->getGrammar()->wrap('rate_limit_events.hit_count');
        $table->upsert(
            $identity + [
                'actor_type' => $actorType,
                'user_id' => $request->user()?->getAuthIdentifier(),
                'method' => mb_substr($request->method(), 0, 10),
                'hit_count' => 1,
                'retry_after_seconds' => max(0, $retryAfter),
                'created_at' => $now,
                'updated_at' => $now,
            ],
            array_keys($identity),
            ['hit_count' => DB::raw("$hits + 1"), 'retry_after_seconds', 'updated_at']
        );
    }
}
