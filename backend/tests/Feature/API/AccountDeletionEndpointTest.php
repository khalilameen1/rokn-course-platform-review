<?php

declare(strict_types=1);

namespace Tests\Feature\API;

use App\Http\Middleware\AppFrontNameSpace;
use App\Models\ApiToken;
use App\Models\CoinEarningMethod;
use App\Models\DeletedSocialRewardTombstone;
use App\Models\SocialAccount;
use App\Models\User;
use App\Services\WelcomeRewardService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

final class AccountDeletionEndpointTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::preventStrayRequests();
        $this->withoutMiddleware([AppFrontNameSpace::class]);
        $this->user = User::query()->forceCreate([
            'name' => 'API Test User',
            'email' => 'test@rokn.test',
            'password' => bcrypt('password123'),
            'role' => 'client',
            'active' => true,
        ]);
        CoinEarningMethod::query()->firstOrCreate(['action_key' => 'register'], [
            'title_ar' => 'هدية التسجيل',
            'title_en' => 'Registration reward',
            'coins_amount' => 20,
            'is_repeatable' => false,
            'is_active' => true,
        ]);
    }

    protected function tearDown(): void
    {
        RateLimiter::clear('auth:127.0.0.1');
        parent::tearDown();
    }

    public function test_apple_revocation_outage_refuses_account_deletion_with_a_stable_code(): void
    {
        $this->configureAppleTestKey();
        Http::fake(['https://appleid.apple.com/auth/revoke' => Http::response([], 503)]);
        SocialAccount::query()->create([
            'user_id' => $this->user->id,
            'provider' => 'apple',
            'provider_user_id' => 'apple-owner-1',
            'apple_client_id' => 'com.rokn',
            'apple_refresh_token' => 'apple-delete-token',
            'last_verified_at' => now(),
        ]);
        $reauthToken = $this->user->generateApiToken('apple', 'apple-owner-1');

        $this->app['auth']->forgetGuards();
        $this->withToken($reauthToken)->postJson('/api/v1/delete-account')
            ->assertStatus(503)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'apple_revocation_unavailable')
            ->assertJsonPath('retryable', true);

        $this->assertDatabaseCount('account_deletion_receipts', 0);
        $this->assertTrue((bool) $this->user->fresh()->active);
        $this->assertNull($this->user->fresh()->deleted_at);
    }

    public function test_unexpected_account_deletion_failure_is_reported_and_leaves_the_account_intact(): void
    {
        Exceptions::fake();
        SocialAccount::query()->create([
            'user_id' => $this->user->id,
            'provider' => 'facebook',
            'provider_user_id' => 'facebook-owner-500',
            'last_verified_at' => now(),
        ]);
        $reauthToken = $this->user->generateApiToken('facebook', 'facebook-owner-500');
        User::saving(static function (User $user): void {
            if ($user->isDirty('active') && ! $user->active) {
                throw new RuntimeException('Simulated failure while erasing the account.');
            }
        });

        $this->app['auth']->forgetGuards();
        $this->withToken($reauthToken)->postJson('/api/v1/delete-account')
            ->assertStatus(500)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'server_error')
            ->assertJsonPath('retryable', true);

        Exceptions::assertReported(RuntimeException::class);
        $this->assertDatabaseCount('account_deletion_receipts', 0);
        $this->assertTrue((bool) $this->user->fresh()->active);
        $this->assertNull($this->user->fresh()->deleted_at);
    }

    public function test_authenticated_user_can_delete_own_account(): void
    {
        $this->user->forceFill([
            'social_provider' => 'facebook',
            'social_id' => 'facebook-owner-1',
        ])->save();
        SocialAccount::query()->create([
            'user_id' => $this->user->id,
            'provider' => 'facebook',
            'provider_user_id' => 'facebook-owner-1',
            'last_verified_at' => now(),
        ]);
        $reauthToken = $this->user->generateApiToken('facebook', 'facebook-owner-1');

        $this->app['auth']->forgetGuards();
        $this->withToken($reauthToken)->postJson('/api/v1/delete-account')
            ->assertOk();

        $deleted = User::withTrashed()->findOrFail($this->user->id);
        $this->assertFalse((bool) $deleted->active);
        $this->assertNotNull($deleted->deleted_at);
    }

    public function test_lost_account_deletion_acknowledgement_can_be_read_after_revocation(): void
    {
        $this->user->forceFill([
            'social_provider' => 'facebook',
            'social_id' => 'facebook-deletion-receipt-owner',
        ])->save();
        SocialAccount::query()->create([
            'user_id' => $this->user->id,
            'provider' => 'facebook',
            'provider_user_id' => 'facebook-deletion-receipt-owner',
            'last_verified_at' => now(),
        ]);
        $olderToken = $this->user->generateApiToken();
        $reauthToken = $this->user->generateApiToken('facebook', 'facebook-deletion-receipt-owner');
        $receipt = '/api/v1/account-deletion/receipt';

        $this->withToken($reauthToken)->getJson($receipt)->assertNotFound();
        $this->app['auth']->forgetGuards();
        $deviceKey = (string) Str::uuid();
        $this->withToken($reauthToken)->postJson('/api/v1/delete-account', [], ['X-Deletion-Recovery' => $deviceKey])->assertOk();
        $this->app['auth']->forgetGuards();

        $this->withToken($olderToken)->getJson($receipt)->assertNotFound();
        $this->withToken($reauthToken)->getJson($receipt)->assertOk()
            ->assertJsonPath('data.deletion_committed', true)
            ->assertHeader('Cache-Control', 'max-age=0, no-store, private');
        $this->assertDatabaseCount('account_deletion_receipts', 1);
        $this->assertDatabaseMissing('account_deletion_receipts', ['token_digest' => $reauthToken]);
        $this->withToken($reauthToken)->postJson('/api/v1/delete-account')->assertUnauthorized();
        $this->travel(31)->minutes();
        $this->withToken($reauthToken)->getJson($receipt)->assertNotFound();
        $this->withToken($olderToken)->getJson($receipt, ['X-Deletion-Recovery' => $deviceKey])->assertNotFound();
        $this->withToken($reauthToken)->getJson($receipt, ['X-Deletion-Recovery' => $deviceKey])->assertOk()
            ->assertJsonPath('data.deletion_committed', true);
    }

    public function test_account_deletion_rejects_an_ordinary_or_wrong_provider_session(): void
    {
        $this->user->forceFill([
            'social_provider' => 'facebook',
            'social_id' => 'facebook-owner-2',
        ])->save();
        SocialAccount::query()->create([
            'user_id' => $this->user->id,
            'provider' => 'google',
            'provider_user_id' => 'google-owner-2',
            'last_verified_at' => now(),
        ]);
        SocialAccount::query()->create([
            'user_id' => $this->user->id,
            'provider' => 'facebook',
            'provider_user_id' => 'facebook-owner-2',
            'last_verified_at' => now(),
        ]);
        $token = $this->user->generateApiToken();

        $this->app['auth']->forgetGuards();
        $this->withToken($token)->postJson('/api/v1/delete-account')
            ->assertForbidden()
            ->assertJsonPath('code', 'social_reauthentication_required');

        SocialAccount::query()
            ->where('user_id', $this->user->id)
            ->where('provider', 'facebook')
            ->where('provider_user_id', 'facebook-owner-2')
            ->update(['last_verified_at' => now()->subMinutes(11)]);
        $staleReauthenticationToken = $this->user->generateApiToken(
            'facebook',
            'facebook-owner-2'
        );
        ApiToken::query()
            ->where('token', hash('sha256', $staleReauthenticationToken))
            ->update(['issued_at' => now()->subMinutes(11)]);

        $this->app['auth']->forgetGuards();
        $this->withToken($staleReauthenticationToken)->postJson('/api/v1/delete-account')
            ->assertForbidden()
            ->assertJsonPath('code', 'social_reauthentication_required');

        $this->assertTrue((bool) $this->user->fresh()->active);
    }

    public function test_linked_provider_reauthentication_is_bound_to_its_bearer(): void
    {
        $this->user->forceFill([
            'social_provider' => 'facebook',
            'social_id' => 'facebook-linked-owner',
        ])->save();
        foreach ([
            ['facebook', 'facebook-linked-owner'],
            ['google', 'google-linked-owner'],
        ] as [$provider, $providerUserId]) {
            SocialAccount::query()->create([
                'user_id' => $this->user->id,
                'provider' => $provider,
                'provider_user_id' => $providerUserId,
                'last_verified_at' => now(),
            ]);
        }

        $googleToken = $this->user->generateApiToken('google', 'google-linked-owner');

        $this->app['auth']->forgetGuards();
        $this->withToken($googleToken)
            ->getJson('/api/v1/user/profile')
            ->assertOk()
            ->assertJsonPath('data.social_provider', 'google');

        $this->app['auth']->forgetGuards();
        $this->withToken($googleToken)
            ->postJson('/api/v1/delete-account')
            ->assertOk();
    }

    public function test_deleted_identity_cannot_repeat_welcome_or_one_time_task_rewards(): void
    {
        config(['social_auth.reward_tombstone_hmac_key' => 'unit-test-tombstone-key']);
        $originalEmail = (string) $this->user->email;
        $providerId = 'raw-provider-id-must-not-be-stored';
        $this->user->forceFill([
            'social_provider' => 'facebook',
            'social_id' => $providerId,
            'email_verified_at' => now(),
        ])->save();
        SocialAccount::query()->create([
            'user_id' => $this->user->id,
            'provider' => 'facebook',
            'provider_user_id' => $providerId,
            'last_verified_at' => now(),
        ]);

        $registerId = (int) CoinEarningMethod::query()
            ->where('action_key', 'register')
            ->value('id');
        $instagramId = (int) DB::table('coin_earning_methods')->insertGetId([
            'action_key' => 'instagram',
            'title_ar' => 'متابعة إنستجرام',
            'title_en' => 'Follow Instagram',
            'coins_amount' => 75,
            'is_repeatable' => false,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $anonymousMethodId = (int) DB::table('coin_earning_methods')->insertGetId([
            'action_key' => null,
            'title_ar' => 'مهمة بدون مفتاح',
            'title_en' => 'Unkeyed task',
            'coins_amount' => 40,
            'is_repeatable' => false,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        foreach ([$registerId, $instagramId, $anonymousMethodId] as $methodId) {
            $this->user->coinEarnings()->create([
                'coin_earning_method_id' => $methodId,
                'amount' => 20,
            ]);
        }

        $reauthToken = $this->user->generateApiToken('facebook', $providerId);
        $this->app['auth']->forgetGuards();
        $this->withToken($reauthToken)->postJson('/api/v1/delete-account')->assertOk();

        $this->assertDatabaseCount('deleted_social_reward_tombstones', 2);
        $tombstone = DeletedSocialRewardTombstone::query()
            ->where('provider', 'facebook')
            ->sole();
        $this->assertSame([
            'method:'.$anonymousMethodId,
            'task:instagram',
            'welcome_bonus',
        ], $tombstone->consumed_reward_keys);
        $this->assertStringNotContainsString($providerId, (string) $tombstone->identity_hmac);
        $this->assertDatabaseMissing('deleted_social_reward_tombstones', [
            'identity_hmac' => $providerId,
        ]);

        $replacement = User::query()->forceCreate([
            'name' => 'Same learner, new account row',
            'email' => 'replacement@rokn.test',
            'password' => bcrypt('irrelevant'),
            'role' => 'client',
            'active' => true,
            'social_provider' => 'facebook',
            'social_id' => $providerId,
            'wallet_coins' => 0,
            'wallet_reward_coins' => 0,
        ]);
        SocialAccount::query()->create([
            'user_id' => $replacement->id,
            'provider' => 'facebook',
            'provider_user_id' => $providerId,
            'last_verified_at' => now(),
        ]);

        $this->assertSame(0, app(WelcomeRewardService::class)->grant($replacement));
        $this->assertDatabaseMissing('wallet_transactions', [
            'user_id' => $replacement->id,
            'category' => 'welcome_bonus',
        ]);

        $replacementToken = $replacement->generateApiToken();
        $this->app['auth']->forgetGuards();
        $this->withToken($replacementToken)
            ->postJson('/api/v1/claim-coins', ['method_id' => $instagramId])
            ->assertOk()
            ->assertJsonPath('data.already_claimed', true)
            ->assertJsonPath('data.earned_amount', 0);
        $this->assertDatabaseMissing('wallet_transactions', [
            'user_id' => $replacement->id,
            'category' => 'task_reward',
        ]);

        $this->app['auth']->forgetGuards();
        $this->withToken($replacementToken)
            ->postJson('/api/v1/claim-coins', ['method_id' => $anonymousMethodId])
            ->assertNotFound();

        $crossProviderReplacement = User::query()->forceCreate([
            'name' => 'Same email via another provider',
            'email' => $originalEmail,
            'password' => bcrypt('irrelevant'),
            'role' => 'client',
            'active' => true,
            'email_verified_at' => now(),
            'social_provider' => 'google',
            'social_id' => 'new-google-provider-id',
            'wallet_coins' => 0,
            'wallet_reward_coins' => 0,
        ]);
        SocialAccount::query()->create([
            'user_id' => $crossProviderReplacement->id,
            'provider' => 'google',
            'provider_user_id' => 'new-google-provider-id',
            'last_verified_at' => now(),
        ]);

        $this->assertSame(
            0,
            app(WelcomeRewardService::class)->grant($crossProviderReplacement)
        );
        $this->assertDatabaseMissing('wallet_transactions', [
            'user_id' => $crossProviderReplacement->id,
            'category' => 'welcome_bonus',
        ]);
    }

    private function configureAppleTestKey(): void
    {
        $configurationPath = storage_path('openssl-test.cnf');
        file_put_contents($configurationPath, "[ req ]\ndistinguished_name = req_distinguished_name\n[ req_distinguished_name ]\n");
        $key = openssl_pkey_new([
            'config' => $configurationPath,
            'private_key_type' => OPENSSL_KEYTYPE_EC,
            'curve_name' => 'prime256v1',
        ]);
        self::assertInstanceOf(\OpenSSLAsymmetricKey::class, $key);
        self::assertTrue(openssl_pkey_export($key, $pem, null, ['config' => $configurationPath]));
        $keyPath = storage_path('apple-test.p8');
        file_put_contents($keyPath, $pem);
        config([
            'services.apple.client_id' => 'com.rokn', 'services.apple.team_id' => 'TESTTEAM01',
            'services.apple.key_id' => 'TESTKEY001', 'services.apple.key_file' => $keyPath,
            'services.apple.private_key_base64' => null,
        ]);
    }
}
