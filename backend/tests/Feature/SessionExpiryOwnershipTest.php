<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Auth\ApiTokenPolicy;
use App\Jobs\PurgeExpiredApiTokens;
use App\Models\ApiToken;
use App\Models\UserDeviceToken;
use App\Services\AdminDeviceSessionReadService;
use App\Services\DeviceLoginService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\API\ApiTestCase;

final class SessionExpiryOwnershipTest extends ApiTestCase
{
    public function test_request_and_device_lists_agree_at_the_expiry_instant(): void
    {
        $this->freezeTime();
        $this->travelTo(now()->startOfSecond());
        $expired = $this->deviceSession(['expired_at' => now()->subSecond()]);
        $boundary = $this->deviceSession(['expired_at' => now()]);
        $active = $this->deviceSession(['expired_at' => now()->addSecond()]);
        $revoked = $this->deviceSession(['revoked_at' => now()]);

        self::assertTrue($expired->hasExpired());
        self::assertTrue($boundary->hasExpired());
        self::assertFalse($active->hasExpired());
        self::assertFalse(app(ApiTokenPolicy::class)($boundary, true));
        self::assertFalse(app(ApiTokenPolicy::class)($revoked, true));
        self::assertSame([$active->token], ApiToken::query()->whereHasNotExpired()->pluck('token')->all());
        self::assertSame([$active->session_id], array_column(
            app(DeviceLoginService::class)->activeDeviceSessions($this->user, null), 'id',
        ));
        $staff = app(AdminDeviceSessionReadService::class)->paginate(null, null, 50, 1);
        self::assertSame([$active->session_id], array_column($staff->items(), 'session_id'));
    }

    public function test_cleanup_keeps_push_for_a_live_session_and_removes_only_orphaned_devices(): void
    {
        $this->freezeTime();
        $this->travelTo(now()->startOfSecond());
        $sharedDevice = (string) Str::uuid();
        $orphanDevice = (string) Str::uuid();
        $this->deviceSession(['device_id' => $sharedDevice, 'expired_at' => now()]);
        $active = $this->deviceSession(['device_id' => $sharedDevice]);
        $this->deviceSession(['device_id' => $orphanDevice, 'expired_at' => now()->subDay()]);
        $revoked = $this->deviceSession(['device_id' => $orphanDevice, 'revoked_at' => now()]);
        foreach ([$sharedDevice, $orphanDevice] as $deviceId) {
            $this->push($deviceId);
        }
        $this->push($orphanDevice, (int) $this->user->id + 1000);

        app()->call([new PurgeExpiredApiTokens, 'handle']);

        self::assertEqualsCanonicalizing([$active->token, $revoked->token], ApiToken::query()->pluck('token')->all());
        self::assertSame([$sharedDevice], UserDeviceToken::query()->where('user_id', $this->user->id)->pluck('device_id')->all());
        self::assertSame(1, UserDeviceToken::query()->where('user_id', (int) $this->user->id + 1000)->count());
    }

    public function test_cleanup_rechecks_a_session_renewed_after_the_batch_was_selected(): void
    {
        $session = $this->deviceSession(['expired_at' => now()->subMinute()]);
        $this->push((string) $session->device_id);
        $dispatcher = DB::connection()->getEventDispatcher();
        $events = clone $dispatcher;
        DB::connection()->setEventDispatcher($events);
        $renewed = false;
        $events->listen(QueryExecuted::class, function (QueryExecuted $query) use ($session, &$renewed): void {
            if ($renewed || ! str_contains($query->sql, 'api_tokens') || ! str_contains($query->sql, 'limit 1000')) {
                return;
            }
            $renewed = true;
            ApiToken::query()->whereKey($session->token)->update(['expired_at' => now()->addDay()]);
        });
        try {
            app()->call([new PurgeExpiredApiTokens, 'handle']);
        } finally {
            DB::connection()->setEventDispatcher($dispatcher);
        }

        self::assertTrue($renewed);
        self::assertNotNull($session->fresh());
        self::assertSame(1, UserDeviceToken::query()->where('device_id', $session->device_id)->count());
    }

    private function deviceSession(array $attributes = []): ApiToken
    {
        return ApiToken::query()->create(array_replace([
            'user_id' => $this->user->id,
            'token' => hash('sha256', (string) Str::uuid()),
            'issued_at' => now()->subDay(),
            'expired_at' => now()->addDay(),
            'session_id' => (string) Str::uuid(),
            'device_id' => (string) Str::uuid(),
            'platform' => 'android',
        ], $attributes));
    }

    private function push(string $deviceId, ?int $userId = null): void
    {
        UserDeviceToken::query()->create([
            'user_id' => $userId ?? $this->user->id,
            'device_id' => $deviceId,
            'device_token' => (string) Str::uuid(),
            'device_type' => 'android',
        ]);
    }
}
