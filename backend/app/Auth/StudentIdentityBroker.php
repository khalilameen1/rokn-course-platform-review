<?php

declare(strict_types=1);

namespace App\Auth;

use App\Exceptions\SocialProviderUnavailableException;
use App\Models\User;
use Firebase\JWT\CachedKeySet;
use Firebase\JWT\JWT;
use GuzzleHttp\Psr7\HttpFactory;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** Browser login reuses the upstream subject already linked to the learner's purchases. */
final class StudentIdentityBroker
{
    public function enabled(string $provider): bool
    {
        return $provider === 'google' && in_array($provider, (array) config('social_auth.keycloak.providers'), true)
            && $this->issuer() !== null
            && filled(config('social_auth.keycloak.client_id'))
            && filled(config('social_auth.keycloak.client_secret'));
    }

    public function available(string $provider): bool
    {
        if (! $this->enabled($provider)) {
            return false;
        }

        return Cache::remember('student-broker:'.hash('sha256', (string) $this->issuer()), 20, function (): bool {
            try {
                $issuer = $this->issuer();

                $discovery = Http::connectTimeout(1)->timeout(2)->withoutRedirecting()
                    ->get($issuer.'/.well-known/openid-configuration');

                return $discovery->successful() && $discovery->json('issuer') === $issuer;
            } catch (ConnectionException) {
                return false;
            }
        });
    }

    public function authorize(string $provider, string $callback, string $state, string $nonce): string
    {
        return $this->endpoint('auth').'?'.http_build_query([
            'client_id' => config('social_auth.keycloak.client_id'), 'redirect_uri' => $callback,
            'response_type' => 'code', 'scope' => 'openid profile', 'state' => $state,
            'nonce' => $nonce, 'kc_idp_hint' => $provider, 'prompt' => 'login', 'ui_locales' => 'ar',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public function exchange(string $code, string $callback): string
    {
        $token = $this->token(['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $callback], 'id_token');

        return 'kc:'.$token;
    }

    /** @return array<string,mixed> */
    public function identity(string $provider, string $credential, ?string $nonceHash): array
    {
        if (! $this->enabled($provider) || ! $nonceHash) {
            throw new InvalidArgumentException('Unexpected identity broker credential.');
        }

        $claims = $this->claims(substr($credential, 3));
        $client = config('social_auth.keycloak.client_id');
        if (($claims->iss ?? null) !== $this->issuer() || ! in_array($client, (array) ($claims->aud ?? []), true)
            || ($claims->azp ?? null) !== $client || ! is_int($claims->exp ?? null)
            || ! is_int($claims->iat ?? null) || $claims->iat < time() - 600
            || ! Str::isUuid($claims->sid ?? '') || ! Str::isUuid($claims->sub ?? '') || ($claims->upstream_provider ?? null) !== $provider
            || ! is_string($claims->upstream_subject ?? null) || $claims->upstream_subject === ''
            || ! is_string($claims->nonce ?? null) || ! hash_equals($nonceHash, hash('sha256', $claims->nonce))) {
            throw new InvalidArgumentException('The broker did not verify this login attempt.');
        }

        // A realm profile can be edited independently of an upstream email address.
        return [
            'id' => $claims->upstream_subject, 'name' => $claims->name ?? null,
            'email' => $claims->upstream_verified_email ?? null,
            'email_verified' => isset($claims->upstream_verified_email),
            'identity_issued_at' => $claims->iat, 'broker_subject' => $claims->sub,
            'broker_session' => $this->sessionKey($claims->sid),
        ];
    }

    /** The client requests a session-specific back-channel notification from the realm. */
    public function logoutSession(string $token): string
    {
        if (! $this->issuer() || ! filled(config('social_auth.keycloak.client_id'))) {
            throw new InvalidArgumentException('Student realm not configured.');
        }

        $claims = $this->claims($token);
        $event = 'http://schemas.openid.net/event/backchannel-logout';
        if (($claims->iss ?? null) !== $this->issuer()
            || ! in_array(config('social_auth.keycloak.client_id'), (array) ($claims->aud ?? []), true)
            || ! is_int($claims->iat ?? null) || abs(time() - $claims->iat) > 600
            || ! is_string($claims->jti ?? null) || $claims->jti === '' || property_exists($claims, 'nonce')
            || ! is_object($claims->events->{$event} ?? null) || ! Str::isUuid($claims->sid ?? '')) {
            throw new InvalidArgumentException('Invalid student logout event.');
        }

        return $this->sessionKey($claims->sid);
    }

    private function claims(string $jwt): object
    {
        $keys = new CachedKeySet($this->endpoint('certs'), OAuthHttpClient::make(5), new HttpFactory,
            app('cache.psr6'), 3600, true, 'RS256');

        return JWT::decode($jwt, $keys);
    }

    private function sessionKey(string $sid): string
    {
        return hash('sha256', $this->issuer().'|'.$sid);
    }

    public function link(User $user, string $subject): void
    {
        $realm = hash('sha256', (string) $this->issuer());
        $rows = DB::table('student_broker_accounts');
        $rows->insertOrIgnore(['realm' => $realm, 'subject' => $subject, 'user_id' => $user->id]);
        $owner = $rows->where('realm', $realm)->where('subject', $subject)->lockForUpdate()->value('user_id');
        if ((int) $owner !== (int) $user->id) {
            throw new \DomainException('social_account_conflict');
        }
    }

    public function deleteFor(User $user): void
    {
        if (! config('social_auth.keycloak.issuer') && ! Schema::hasTable('student_broker_accounts')) {
            return;
        }
        $accounts = DB::table('student_broker_accounts')->where('user_id', $user->id)->get();
        if ($accounts->isEmpty()) {
            return;
        }

        try {
            $issuer = $this->issuer() ?? throw new \RuntimeException;
            $admin = str_replace('/realms/', '/admin/realms/', $issuer);
            $token = $this->token(['grant_type' => 'client_credentials', 'scope' => 'kc-admin-api'], 'access_token');
            foreach ($accounts as $account) {
                if (! hash_equals($account->realm, hash('sha256', $issuer))) {
                    throw new \RuntimeException;
                }
                $response = Http::withToken($token)->timeout(8)->withoutRedirecting()
                    ->delete($admin.'/users/'.rawurlencode($account->subject));
                if ($response->status() !== 404) {
                    $response->throw();
                    if ($response->status() !== 204) {
                        throw new \RuntimeException;
                    }
                }
            }
        } catch (\Exception) {
            throw new StudentBrokerErasureUnavailable;
        }

        DB::table('student_broker_accounts')->where('user_id', $user->id)->delete();
    }

    private function token(array $grant, string $key): string
    {
        $response = Http::asForm()->timeout(8)->withoutRedirecting()->post($this->endpoint('token'), [
            ...$grant, 'client_id' => config('social_auth.keycloak.client_id'),
            'client_secret' => config('social_auth.keycloak.client_secret'),
        ]);
        if (! $response->successful() || ! is_string($value = $response->json($key)) || $value === '') {
            throw new SocialProviderUnavailableException('Student identity broker did not issue a token.');
        }

        return $value;
    }

    private function endpoint(string $action): string
    {
        return ($this->issuer() ?? throw new SocialProviderUnavailableException('Student identity broker not configured.'))
            .'/protocol/openid-connect/'.$action;
    }

    private function issuer(): ?string
    {
        $issuer = rtrim((string) config('social_auth.keycloak.issuer'), '/');
        $parts = parse_url($issuer);
        if (! is_array($parts) || empty($parts['host']) || array_intersect(['query', 'fragment', 'user', 'pass'], array_keys($parts))
            || ! preg_match('~/realms/[a-zA-Z0-9._-]+$~D', $parts['path'] ?? '')) {
            return null;
        }
        $local = app()->environment('local', 'testing') && in_array($parts['host'], ['localhost', '127.0.0.1'], true);

        return ($parts['scheme'] ?? null) === 'https' || ($local && ($parts['scheme'] ?? null) === 'http') ? $issuer : null;
    }
}
