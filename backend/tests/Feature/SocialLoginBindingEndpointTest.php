<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Controllers\API\SignController;
use App\Models\SocialAccount;
use App\Models\User;
use App\Services\GoogleService;
use App\Services\SocialOAuthAttemptService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

final class SocialLoginBindingEndpointTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::preventStrayRequests();
        config([
            'social_auth.providers' => ['google'],
            'social_auth.return_urls' => ['rokn://auth'],
            'services.google.client_id' => 'test-client-id',
            'services.google.client_secret' => 'test-client-secret',
        ]);
    }

    public function test_browser_completion_creates_one_account_and_replays_the_same_native_session(): void
    {
        $this->app->bind(SignController::class,
            static fn () => throw new \LogicException('Browser completion must not call a sibling controller.'));
        $this->verifiedGoogle();
        $payload = $this->completionPayload();
        $payload['role'] = 'admin';
        $payload['active'] = false;
        $first = $this->withHeaders([
            'Accept-Language' => 'en', 'X-Rokn-Platform' => 'android',
            'X-Rokn-Device-Class' => 'phone', 'X-Rokn-App-Version' => '1.0.61',
            'X-Rokn-App-Build' => '62',
        ])
            ->postJson('/api/v1/social-auth/complete', $payload)->assertOk()
            ->assertJsonPath('data.user.social_provider', 'google');
        $token = $first->json('data.api_token');
        self::assertIsString($token);
        self::assertNotSame('', $token);
        $user = User::query()->sole();
        self::assertSame('learner@example.test', $user->email);
        self::assertSame('client', $user->role);
        self::assertTrue((bool) $user->active);
        self::assertFalse($user->isFillable('role'));
        self::assertSame('en', $user->preferred_locale);
        self::assertSame('google-native-id', SocialAccount::query()->sole()->provider_user_id);
        self::assertSame(1, DB::table('api_tokens')->where('token', hash('sha256', $token))->count());
        $stored = DB::table('api_tokens')->sole();
        self::assertSame($payload['device_id'], $stored->device_id);
        self::assertSame('android', $stored->platform);
        self::assertSame('phone', $stored->device_class);
        self::assertSame('1.0.61', $stored->app_version);
        self::assertSame('62', $stored->app_build);
        $walletBefore = DB::table('wallet_transactions')->count();
        $this->postJson('/api/v1/social-auth/complete', $payload)->assertOk()
            ->assertJsonPath('data.api_token', $token);
        self::assertSame(1, User::query()->count());
        self::assertSame(1, SocialAccount::query()->count());
        self::assertSame(1, DB::table('api_tokens')->count());
        self::assertSame($walletBefore, DB::table('wallet_transactions')->count());
        Http::assertNothingSent();
    }

    public function test_account_link_conflict_keeps_completion_retryable_without_issuing_a_session(): void
    {
        User::query()->forceCreate([
            'name' => 'Existing learner', 'email' => 'learner@example.test',
            'password' => 'unused', 'role' => 'client', 'active' => true,
            'email_verified_at' => null,
        ]);
        $this->verifiedGoogle();
        $payload = $this->completionPayload();
        $this->postJson('/api/v1/social-auth/complete', $payload)->assertStatus(409)
            ->assertJsonPath('code', 'social_account_conflict');
        self::assertSame(1, User::query()->count());
        self::assertSame(0, SocialAccount::query()->count());
        self::assertSame(0, DB::table('api_tokens')->count());
        $attempt = app(SocialOAuthAttemptService::class)->inspectCompletion($payload['code']);
        self::assertNotNull($attempt);
        self::assertNull($attempt->completion_consumed_at);
        self::assertNull($attempt->completion_claim_id);
        Http::assertNothingSent();
    }

    public function test_reauthentication_with_wrong_google_account_does_not_start_a_new_login(): void
    {
        $owner = $this->learner('another-provider-subject');
        $token = $owner->generateApiToken('google', 'another-provider-subject');
        $beforeTokens = DB::table('api_tokens')->count();
        $beforeWallet = DB::table('wallet_transactions')->count();
        $this->verifiedGoogle();

        $this->withToken($token)->postJson('/api/v1/social-auth/reauthenticate', $this->completionPayload())
            ->assertForbidden()
            ->assertJsonPath('code', 'social_reauthentication_identity_mismatch');
        self::assertSame(1, User::query()->count());
        self::assertSame(1, SocialAccount::query()->count());
        self::assertSame($beforeTokens, DB::table('api_tokens')->count());
        self::assertSame($beforeWallet, DB::table('wallet_transactions')->count());
    }

    public function test_matching_reauthentication_reply_replays_only_with_the_original_bearer(): void
    {
        $owner = $this->learner('google-native-id');
        $original = $owner->generateApiToken('google', 'google-native-id');
        $payload = $this->completionPayload();
        $this->verifiedGoogle();

        $response = $this->withToken($original)->postJson('/api/v1/social-auth/reauthenticate', $payload)
            ->assertOk()
            ->assertJsonPath('data.user.id', $owner->id)
            ->assertJsonPath('data.welcome_bonus_granted', 0);
        $replacement = $response->json('data.api_token');
        self::assertNotSame($original, $replacement);
        self::assertSame(0, DB::table('wallet_transactions')->count());
        $this->app['auth']->forgetGuards();
        $this->withToken($replacement)->postJson('/api/v1/social-auth/reauthenticate', $payload)->assertGone();
        $this->withToken($original)->postJson('/api/v1/social-auth/complete', $payload)->assertGone();
        $this->withToken($original)->postJson('/api/v1/social-auth/reauthenticate', $payload)
            ->assertOk()
            ->assertJsonPath('data.api_token', $replacement);
    }

    public function test_transient_session_failure_does_not_burn_social_completion_code(): void
    {
        config([
            'social_auth.providers' => ['google'],
            'services.google.client_id' => 'test-client',
            'services.google.client_secret' => 'test-secret',
        ]);
        $verifier = str_repeat('v', 43);
        $challenge = rtrim(strtr(
            base64_encode(hash('sha256', $verifier, true)),
            '+/',
            '-_'
        ), '=');
        $completionCode = str_repeat('c', 64);
        $deviceId = (string) Str::uuid();
        $attempts = app(SocialOAuthAttemptService::class);
        $attempt = $attempts->begin(
            str_repeat('s', 64),
            'google',
            'rokn://auth',
            $challenge
        );
        $attempts->issueCompletion(
            $attempt,
            $completionCode,
            Crypt::encryptString('provider-token')
        );

        $verificationCalls = 0;
        $this->mock(GoogleService::class)->shouldReceive('verify')->twice()
            ->andReturnUsing(function () use (&$verificationCalls): array {
                if (++$verificationCalls === 1) {
                    throw new ConnectionException('Temporary provider outage');
                }

                return [
                    'id' => 'retryable-google-identity',
                    'name' => 'Retry learner',
                    'email' => 'retry-learner@example.test',
                    'email_verified' => true,
                ];
            });

        $this->postJson('/api/v1/social-auth/complete', [
            'code' => $completionCode,
            'code_verifier' => $verifier,
            'device_id' => $deviceId,
            'device_os' => 'android',
            'device_type' => 'android',
        ])->assertStatus(503);

        $this->assertDatabaseHas('social_oauth_attempts', [
            'id' => $attempt->id,
            'completion_processing_at' => null,
            'completion_consumed_at' => null,
        ]);

        $this->postJson('/api/v1/social-auth/complete', [
            'code' => $completionCode,
            'code_verifier' => $verifier,
            'device_id' => $deviceId,
            'device_os' => 'android',
            'device_type' => 'android',
        ])->assertOk();

        $this->assertDatabaseMissing('social_oauth_attempts', [
            'id' => $attempt->id,
            'completion_consumed_at' => null,
        ]);
        self::assertNull($attempt->fresh()->encrypted_token);
    }

    public function test_android_google_completes_only_its_own_attempt_and_replays_the_session(): void
    {
        $verifier = Str::random(64);
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        $start = $this->postJson('/api/v1/social-auth/google/android', ['code_challenge' => $challenge])
            ->assertOk()->assertJsonPath('data.client_id', 'test-client-id')->json('data');
        $payload = ['code' => $start['code'], 'code_verifier' => $verifier, 'id_token' => 'header.payload.signature',
            'device_id' => (string) Str::uuid(), 'device_os' => 'android'];

        $this->postJson('/api/v1/social-auth/complete', ['code_verifier' => Str::random(64)] + $payload)
            ->assertStatus(422)->assertJsonPath('code', 'social_login_pkce_mismatch');
        $this->mock(GoogleService::class)->shouldReceive('verify')->once()
            ->with($payload['id_token'], hash('sha256', $start['nonce']))->andReturn([
                'id' => 'android-learner', 'name' => 'Learner', 'email' => 'learner@example.test', 'email_verified' => true,
            ]);
        $first = $this->postJson('/api/v1/social-auth/complete', $payload)->assertOk()
            ->assertJsonPath('data.user.social_provider', 'google')->json('data.api_token');
        $this->postJson('/api/v1/social-auth/complete', $payload)->assertOk()->assertJsonPath('data.api_token', $first);
        self::assertSame(1, User::count());
    }

    private function verifiedGoogle(): void
    {
        $this->mock(GoogleService::class)->shouldReceive('verify')->once()->andReturn([
            'id' => 'google-native-id', 'name' => 'Provider learner',
            'email' => 'LEARNER@example.test', 'email_verified' => true,
        ]);
    }

    private function learner(string $subject): User
    {
        $user = User::query()->forceCreate([
            'name' => 'Existing learner', 'email' => 'owner@example.test',
            'password' => 'unused', 'role' => 'client', 'active' => true,
            'social_provider' => 'google', 'social_id' => $subject,
        ]);
        SocialAccount::query()->create([
            'user_id' => $user->id, 'provider' => 'google', 'provider_user_id' => $subject,
        ]);

        return $user;
    }

    private function completionPayload(): array
    {
        $verifier = Str::random(64);
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        $code = Str::random(64);
        $attempts = app(SocialOAuthAttemptService::class);
        $attempt = $attempts->begin(Str::random(64), 'google', 'rokn://auth', $challenge);
        $attempts->issueCompletion($attempt, $code, Crypt::encryptString('provider-token'));

        return ['code' => $code, 'code_verifier' => $verifier,
            'device_id' => (string) Str::uuid(), 'device_os' => 'android'];
    }
}
