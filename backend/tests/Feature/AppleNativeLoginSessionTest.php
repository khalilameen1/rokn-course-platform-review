<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\SocialAccount;
use App\Models\User;
use App\Services\DeviceLoginService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\AppleIdentityFixture;
use Tests\TestCase;

final class AppleNativeLoginSessionTest extends TestCase
{
    use AppleIdentityFixture;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::preventStrayRequests();
        config(['social_auth.providers' => ['apple']]);
        $this->configureAppleIdentityFixture();
    }

    protected function tearDown(): void
    {
        $this->cleanupAppleIdentityFixture();
        parent::tearDown();
    }

    public function test_native_apple_login_and_identical_retry_preserve_identity_and_exchange_once(): void
    {
        $payload = $this->nativePayload();
        $response = $this->postJson('/api/v1/social-login', $payload)->assertOk()
            ->assertJsonPath('data.user.name', 'طالب رُكن')
            ->assertJsonPath('data.user.social_provider', 'apple')
            ->assertJsonPath('data.user.preferred_locale', 'en');
        $bearer = $response->json('data.api_token');
        self::assertTrue(DB::table('api_tokens')->where('token', hash('sha256', $bearer))
            ->where('auth_provider', 'apple')->where('auth_provider_user_id', 'apple-user-123')->exists());
        $link = SocialAccount::query()->sole();
        self::assertSame('com.rokn.app', $link->apple_client_id);
        self::assertSame('native-refresh-fixture', $link->apple_refresh_token);
        self::assertNotSame('native-refresh-fixture', $link->getRawOriginal('apple_refresh_token'));
        $walletCount = DB::table('wallet_transactions')->count();
        $this->postJson('/api/v1/social-login', $payload)->assertOk()
            ->assertJsonPath('data.welcome_bonus_granted', 0);
        self::assertSame(1, User::query()->count());
        self::assertSame(1, SocialAccount::query()->count());
        self::assertSame($walletCount, DB::table('wallet_transactions')->count());
        self::assertCount(1, Http::recorded(fn ($request) => $request->url() === 'https://appleid.apple.com/auth/token'));
    }

    public function test_old_signed_identity_cannot_use_caller_supplied_browser_context_to_skip_freshness(): void
    {
        $payload = $this->nativePayload(time() - 700);
        $payload += [
            'social_attempt_started_at' => now()->toISOString(),
            'social_browser_attempt_verified' => true,
            'social_oauth_attempt_id' => 1,
            'social_oauth_completion_claim_id' => (string) Str::uuid(),
        ];
        $this->postJson('/api/v1/social-login', $payload)->assertStatus(410)
            ->assertJsonPath('code', 'social_login_fresh_attempt_required');
        self::assertSame(0, User::query()->count());
        self::assertSame(0, DB::table('api_tokens')->count());
    }

    public function test_native_reauthentication_can_only_confirm_the_existing_owner(): void
    {
        $login = $this->nativePayload(stubExchange: false);
        $wrongAccount = $this->nativePayload(subject: 'different-apple-account', nonceDigit: '5', stubExchange: false);
        $matchingAccount = $this->nativePayload(nonceDigit: '6', stubExchange: false);
        $exchange = Http::sequence();
        foreach ([$login, $wrongAccount, $matchingAccount] as $payload) {
            $exchange->push(['id_token' => $payload['token'], 'refresh_token' => 'native-refresh-fixture']);
        }
        Http::fake(['https://appleid.apple.com/auth/token' => $exchange]);
        $data = $this->postJson('/api/v1/social-login', $login)->assertOk()->json('data');
        $walletCount = DB::table('wallet_transactions')->count();

        $this->app['auth']->forgetGuards();
        $this->withToken($data['api_token'])->postJson('/api/v1/social-login/reauthenticate', $wrongAccount)
            ->assertForbidden()->assertJsonPath('code', 'social_reauthentication_identity_mismatch');
        self::assertSame(1, User::query()->count());
        self::assertSame(1, SocialAccount::query()->count());
        self::assertSame(1, DB::table('api_tokens')->count());
        self::assertSame($walletCount, DB::table('wallet_transactions')->count());

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/social-login/reauthenticate', $matchingAccount)
            ->assertOk()->assertJsonPath('data.user.id', $data['user']['id'])
            ->assertJsonPath('data.welcome_bonus_granted', 0);
        self::assertSame(1, SocialAccount::query()->count());
        self::assertSame($walletCount, DB::table('wallet_transactions')->count());
    }

    public function test_a_linked_account_that_joins_staff_must_use_the_dashboard(): void
    {
        $payload = $this->nativePayload();
        $credentials = $this->postJson('/api/v1/social-login', $payload, [
            'X-Rokn-Session-Protocol' => 'rotating-v1',
        ])->assertOk()->json('data');
        User::query()->sole()->forceFill(['role' => 'admin'])->save();

        $this->postJson('/api/v1/social-login', $payload)->assertForbidden()
            ->assertJsonPath('code', 'staff_sign_in_required');
        $this->postJson('/api/v1/session/refresh', [
            'refresh_token' => $credentials['refresh_token'], 'exchange_id' => (string) Str::uuid(),
        ])->assertUnauthorized()->assertJsonPath('code', 'refresh_token_invalid');

        self::assertNotNull(DB::table('api_tokens')->sole()->revoked_at);
        self::assertSame(1, SocialAccount::query()->count());
    }

    public function test_native_reauthentication_can_recover_a_committed_reply(): void
    {
        Setting::query()->create(['device_login_policy' => DeviceLoginService::POLICY_SINGLE]);
        $login = $this->nativePayload(stubExchange: false);
        $confirmation = $this->nativePayload(nonceDigit: '5', stubExchange: false);
        $confirmation['device_id'] = $login['device_id'];
        $exchange = Http::sequence();
        foreach ([$login, $confirmation] as $payload) {
            $exchange->push(['id_token' => $payload['token'], 'refresh_token' => 'native-refresh-fixture']);
        }
        Http::fake(['https://appleid.apple.com/auth/token' => $exchange]);

        $headers = ['X-Rokn-Session-Protocol' => 'rotating-v1'];
        $original = $this->postJson('/api/v1/social-login', $login, $headers)->assertOk()->json('data');
        $headers['Authorization'] = 'Bearer '.$original['api_token'];
        $this->app['auth']->forgetGuards();
        $first = $this->postJson('/api/v1/social-login/reauthenticate', $confirmation, $headers)->assertOk()->json('data');
        self::assertNotSame($original['api_token'], $first['api_token']);

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/user/profile', $headers)->assertUnauthorized();
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/social-login/reauthenticate', $confirmation, $headers)
            ->assertOk()->assertJsonPath('data.api_token', $first['api_token'])
            ->assertJsonPath('data.refresh_token', $first['refresh_token']);
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/social-login/reauthenticate', $confirmation, ['Authorization' => 'Bearer other-session'])
            ->assertUnauthorized();
        self::assertSame(1, DB::table('api_tokens')->whereNull('revoked_at')->count());
        self::assertCount(2, Http::recorded(fn ($request) => $request->url() === 'https://appleid.apple.com/auth/token'));

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/session/revoke', ['refresh_token' => $first['refresh_token']])->assertOk();
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/social-login/reauthenticate', $confirmation, $headers)->assertUnauthorized();
    }

    public function test_native_session_rotates_after_expiry_and_recovers_the_same_exchange(): void
    {
        $credentials = $this->postJson('/api/v1/social-login', $this->nativePayload(), [
            'X-Rokn-Session-Protocol' => 'rotating-v1',
        ])->assertOk()->assertJsonStructure(['data' => ['api_token', 'refresh_token', 'access_expires_at']])->json('data');
        $issuedSession = DB::table('api_tokens')->sole();

        $this->travel(16)->minutes();
        $this->app['auth']->forgetGuards();
        $this->withToken($credentials['api_token'])->getJson('/api/v1/user/profile')
            ->assertUnauthorized()->assertJsonPath('code', 'access_token_expired');
        $this->app['auth']->forgetGuards();
        $this->withToken($credentials['api_token'])->getJson('/api/v1/courses/1/details')
            ->assertUnauthorized()->assertJsonPath('code', 'access_token_expired');
        $this->app['auth']->forgetGuards();
        $this->withToken('unknown-session')->getJson('/api/v1/courses/1/details')
            ->assertUnauthorized()->assertJsonPath('code', 'unauthenticated');
        $exchange = ['refresh_token' => $credentials['refresh_token'], 'exchange_id' => (string) Str::uuid()];
        $new = $this->postJson('/api/v1/session/refresh', $exchange)->assertOk()->json('data');
        $this->postJson('/api/v1/session/refresh', $exchange)->assertOk()->assertJsonPath('data', $new);
        self::assertNotSame($credentials['api_token'], $new['api_token']);
        self::assertNotSame($credentials['refresh_token'], $new['refresh_token']);
        $rotated = DB::table('api_tokens')->sole();
        self::assertSame($issuedSession->session_id, $rotated->session_id);
        self::assertSame($issuedSession->issued_at, $rotated->issued_at);
        self::assertSame($issuedSession->expired_at, $rotated->expired_at);
        self::assertSame(hash('sha256', $new['api_token']), $rotated->token);

        $this->app['auth']->forgetGuards();
        $this->withToken($new['api_token'])->getJson('/api/v1/user/profile')->assertOk();
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/logout')->assertOk();
        $this->postJson('/api/v1/session/refresh', [
            'refresh_token' => $new['refresh_token'], 'exchange_id' => (string) Str::uuid(),
        ])->assertUnauthorized()->assertJsonPath('code', 'refresh_token_invalid');
    }

    public function test_a_superseded_refresh_cannot_start_a_second_exchange(): void
    {
        $first = $this->postJson('/api/v1/social-login', $this->nativePayload(), [
            'X-Rokn-Session-Protocol' => 'rotating-v1',
        ])->assertOk()->json('data');
        $second = $this->postJson('/api/v1/session/refresh', [
            'refresh_token' => $first['refresh_token'], 'exchange_id' => (string) Str::uuid(),
        ])->assertOk()->json('data');
        $this->postJson('/api/v1/session/refresh', [
            'refresh_token' => $first['refresh_token'], 'exchange_id' => (string) Str::uuid(),
        ])->assertUnauthorized();
        $this->app['auth']->forgetGuards();
        $this->withToken($second['api_token'])->getJson('/api/v1/user/profile')->assertUnauthorized();
        self::assertNotNull(DB::table('api_tokens')->value('revoked_at'));
    }

    public function test_logout_can_revoke_a_rotating_session_after_the_access_token_has_expired(): void
    {
        $credentials = $this->postJson('/api/v1/social-login', $this->nativePayload(), [
            'X-Rokn-Session-Protocol' => 'rotating-v1',
        ])->assertOk()->json('data');
        $this->travel(16)->minutes();
        $body = ['refresh_token' => $credentials['refresh_token']];
        $this->postJson('/api/v1/session/revoke', $body)->assertOk();
        $this->postJson('/api/v1/session/revoke', $body)->assertOk();
        $this->postJson('/api/v1/session/refresh', $body + ['exchange_id' => (string) Str::uuid()])
            ->assertUnauthorized()->assertJsonPath('code', 'refresh_token_invalid');
    }

    public function test_wrong_native_nonce_is_rejected_before_an_authorization_exchange(): void
    {
        $payload = $this->nativePayload();
        $payload['nonce'] = str_repeat('9', 64);
        $this->postJson('/api/v1/social-login', $payload)->assertStatus(422)
            ->assertJsonPath('code', 'social_identity_verification_failed');
        self::assertSame(0, User::query()->count());
        self::assertCount(0, Http::recorded(fn ($request) => $request->url() === 'https://appleid.apple.com/auth/token'));
    }

    private function nativePayload(
        ?int $issuedAt = null,
        string $subject = 'apple-user-123',
        string $nonceDigit = '4',
        bool $stubExchange = true
    ): array {
        $nonce = str_repeat($nonceDigit, 64);
        $token = $this->identityToken(hash('sha256', $nonce), $subject, $issuedAt);
        if ($stubExchange) {
            Http::fake(['https://appleid.apple.com/auth/token' => Http::response([
                'id_token' => $token, 'refresh_token' => 'native-refresh-fixture',
            ])]);
        }

        return [
            'provider' => 'apple', 'token' => $token, 'nonce' => $nonce,
            'authorization_code' => 'native-auth-code-'.$nonceDigit, 'provider_name' => 'طالب رُكن',
            'device_id' => (string) Str::uuid(), 'device_os' => 'ios',
            'device_token' => 'apple-push-fixture', 'preferred_locale' => 'en',
        ];
    }
}
