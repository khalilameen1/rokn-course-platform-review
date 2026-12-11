<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Auth\StudentBrokerErasureUnavailable;
use App\Auth\StudentIdentityBroker;
use App\Models\User;
use App\Services\SocialAuthProviderRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

final class StudentIdentityBrokerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'social_auth.keycloak.issuer' => 'https://identity.rokn.test/realms/learners',
            'social_auth.keycloak.client_id' => 'learner',
            'social_auth.keycloak.client_secret' => 'local-fixture',
            'social_auth.keycloak.providers' => ['google'],
            'services.google.client_id' => 'direct-google-client',
            'services.google.client_secret' => 'direct-fixture',
        ]);
        Http::preventStrayRequests();
    }

    public function test_unavailable_broker_leaves_google_login_available_and_apple_native(): void
    {
        Http::fake(['identity.rokn.test/*' => Http::response([], 503)]);
        $response = $this->get('/api/v1/social-auth/google/start?'.http_build_query([
            'return_to' => 'rokn://auth', 'code_challenge' => str_repeat('A', 43), 'code_challenge_method' => 'S256',
        ]))->assertRedirect();
        self::assertSame('accounts.google.com', parse_url((string) $response->headers->get('location'), PHP_URL_HOST));
        self::assertFalse(app(StudentIdentityBroker::class)->enabled('apple'));
    }

    public function test_realm_subject_cannot_be_claimed_by_another_student(): void
    {
        $broker = app(StudentIdentityBroker::class);
        $subject = (string) Str::uuid();
        $owner = $this->learner();
        $other = $this->learner();
        $broker->link($owner, $subject);
        $broker->link($owner, $subject);
        try {
            $broker->link($other, $subject);
            self::fail('One upstream account must not span two Rokn owners.');
        } catch (\DomainException $error) {
            self::assertSame('social_account_conflict', $error->getMessage());
        }
        self::assertSame([$owner->id], DB::table('student_broker_accounts')->pluck('user_id')->all());
    }

    public function test_remote_erasure_can_be_retried_without_losing_the_owner_reference(): void
    {
        Http::fake([
            '*/token' => Http::response(['access_token' => 'server-credential']),
            '*/users/*' => Http::sequence()->pushStatus(503)->pushStatus(404),
        ]);
        $broker = app(StudentIdentityBroker::class);
        $owner = $this->learner();
        $broker->link($owner, (string) Str::uuid());
        try {
            $broker->deleteFor($owner);
            self::fail('The owner mapping must remain available if the broker is down.');
        } catch (StudentBrokerErasureUnavailable) {
            $this->assertDatabaseHas('student_broker_accounts', ['user_id' => $owner->id]);
        }
        $broker->deleteFor($owner);
        $this->assertDatabaseMissing('student_broker_accounts', ['user_id' => $owner->id]);
    }

    public function test_realm_logout_ends_only_the_corresponding_app_session(): void
    {
        $owner = $this->learner();
        $sid = (string) Str::uuid();
        $issuer = config('social_auth.keycloak.issuer');
        $rsa = \phpseclib4\Crypt\RSA::createKey(2048);
        $jwk = json_decode($rsa->getPublicKey()->toString('JWK'), true, flags: JSON_THROW_ON_ERROR)['keys'][0];
        Http::fake([$issuer.'/.well-known/openid-configuration' => Http::response(['issuer' => $issuer]),
            $issuer.'/protocol/openid-connect/certs' => Http::response([
            'keys' => [array_merge($jwk, ['kid' => 'realm-key', 'alg' => 'RS256'])],
        ])]);
        $sign = fn (array $claims): string => \Firebase\JWT\JWT::encode($claims, $rsa->toString('PKCS8'), 'RS256', 'realm-key');
        $claims = ['iss' => $issuer, 'aud' => 'learner', 'iat' => time(), 'exp' => time() + 300,
            'sub' => (string) Str::uuid(), 'sid' => $sid];
        $verified = app(SocialAuthProviderRegistry::class)->verifyIdentity('google', 'kc:'.$sign($claims + [
            'azp' => 'learner', 'upstream_provider' => 'google', 'upstream_subject' => 'google-id', 'nonce' => 'first-login',
        ]), hash('sha256', 'first-login'));
        $issued = DB::transaction(fn () => app(\App\Services\NativeLoginSessionService::class)->issueWithinTransaction(
            (int) $owner->id, 'google', 'google-id', ['device_id' => (string) Str::uuid(), 'rotating_session' => true],
            brokerSession: $verified['broker_session'],
        ));
        $native = $owner->generateApiToken('apple', 'apple-id');
        $refresh = $issued['credentials']['refresh_token'];
        $event = $claims + ['jti' => (string) Str::uuid(), 'events' => ['http://schemas.openid.net/event/backchannel-logout' => (object) []]];
        $path = '/api/v1/social-auth/broker/logout';
        $this->post($path, ['logout_token' => $sign($event + ['nonce' => 'wrong-kind'])])->assertStatus(400);
        $this->post($path, ['logout_token' => $sign(array_replace($event, ['aud' => 'another-client']))])->assertStatus(400);
        self::assertSame(2, $owner->apiTokens()->whereHasNotExpired()->count());
        $this->post($path, ['logout_token' => $sign($event)])->assertOk();
        $this->post($path, ['logout_token' => $sign($event)])->assertOk();
        self::assertNull(app(\App\Services\NativeSessionRotationService::class)->refresh($refresh, (string) Str::uuid()));
        self::assertSame(hash('sha256', $native), $owner->apiTokens()->whereHasNotExpired()->sole()->token);
        self::assertFalse(DB::transaction(fn () => app(\App\Services\DeviceLoginService::class)->claimBrokerSession($verified['broker_session'])));
    }

    private function learner(): User
    {
        return User::query()->forceCreate([
            'name' => 'طالب ركن', 'email' => Str::uuid().'@rokn.test', 'role' => 'client', 'active' => true,
        ]);
    }
}
