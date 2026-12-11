<?php

declare(strict_types=1);

namespace App\Http\Controllers\API;

use App\Auth\OAuthHttpClient;
use App\Auth\SocialLoginCredentials;
use App\Auth\StudentIdentityBroker;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\ClientDeviceInput;
use App\Http\Responses\SocialLoginResponse;
use App\Models\ApiToken;
use App\Models\SocialOAuthAttempt;
use App\Models\User;
use App\Services\ApiResponseService;
use App\Services\DeviceLoginService;
use App\Services\SocialAuthProviderRegistry;
use App\Services\SocialLoginAction;
use App\Services\SocialOAuthAttemptService;
use App\Support\FacebookGraphVersion;
use App\Support\RoknLocale;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Laravel\Socialite\Two\AbstractProvider;
use Laravel\Socialite\Two\FacebookProvider;
use Laravel\Socialite\Two\GoogleProvider;
use ParagonIE\ConstantTime\Base64UrlSafe;
use RuntimeException;

final class SocialOAuthController extends Controller
{
    public function __construct(
        private readonly SocialAuthProviderRegistry $socialProviders,
        private readonly SocialOAuthAttemptService $attempts,
        private readonly ApiResponseService $responses,
        private readonly DeviceLoginService $devices
    ) {}

    public function startGoogleAndroid(Request $request): JsonResponse
    {
        abort_unless($this->socialProviders->googleAndroidAvailable(), 404);
        $validated = $request->validate([
            'code_challenge' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{43}$/D'],
        ]);

        return $this->responses->success(
            $this->attempts->beginGoogleAndroid($validated['code_challenge']) + [
                'client_id' => config('services.google.client_id'),
            ],
            ''
        );
    }

    public function start(Request $request, string $socialProvider): RedirectResponse
    {
        $provider = $this->provider($socialProvider);
        $pkce = $request->validate([
            'code_challenge' => ['required', 'string', 'min:43', 'max:128', 'regex:/^[A-Za-z0-9_-]+$/'],
            'code_challenge_method' => ['required', 'in:S256'],
        ]);
        $challenge = trim((string) $pkce['code_challenge']);
        $returnTo = (string) $request->query('return_to', 'rokn://auth');
        if (! in_array($returnTo, $this->allowedReturnUrls(), true)) {
            abort(422, 'تعذّر بدء تسجيل الدخول');
        }

        if (! $this->socialProviders->isReady($provider)) {
            return $this->redirectToApp($returnTo, [
                'error' => 'provider_unavailable',
                'attempt' => $challenge,
            ]);
        }

        $broker = app(StudentIdentityBroker::class);
        $brokered = $broker->available($provider);
        $state = ($brokered ? 'kc.' : '').Str::random(64);
        $nonce = $brokered || $provider === 'google' ? Str::random(64) : null;
        $attempt = null;

        try {
            $attempt = $this->attempts->begin(
                $state,
                $provider,
                $returnTo,
                $challenge,
                $nonce
            );

            return redirect()->away($brokered
                ? $broker->authorize($provider, $this->callbackUrl($provider), $state, (string) $nonce)
                : $this->authorizationUrl($provider, $state, $nonce));
        } catch (\Throwable $exception) {
            report($exception);
            if ($attempt) {
                try {
                    $attempt->delete();
                } catch (\Throwable $cleanupException) {
                    report($cleanupException);
                }
            }

            return $this->redirectToApp($returnTo, [
                'error' => 'provider_unavailable',
                'attempt' => $challenge,
            ]);
        }
    }

    public function callback(Request $request, string $socialProvider): RedirectResponse
    {
        $provider = $this->provider($socialProvider);
        $state = (string) $request->query('state', '');
        // Inspect first so a callback sent to the wrong provider cannot burn a
        // legitimate state value. The atomic pull happens only after all
        // callback constraints match.
        $stateAttempt = $state !== '' ? $this->attempts->inspectState($state) : null;
        if (! $stateAttempt && $state !== '') {
            $replayAttempt = $this->attempts->waitForCallbackReplay(
                $state,
                $provider,
                $this->requestTimeout() + 2
            );
            if ($replayAttempt) {
                try {
                    $completionCode = Crypt::decryptString(
                        (string) $replayAttempt->encrypted_completion_code
                    );

                    return $this->redirectToApp(
                        (string) $replayAttempt->return_to,
                        $this->callbackPayload($replayAttempt, ['code' => $completionCode])
                    );
                } catch (\Throwable $exception) {
                    report($exception);

                    return $this->redirectToApp(
                        (string) $replayAttempt->return_to,
                        $this->callbackPayload($replayAttempt, ['error' => 'login_cancelled'])
                    );
                }
            }

        }
        $knownAttempt = ! $stateAttempt && $state !== ''
            ? $this->attempts->inspectKnownState($state, $provider)
            : null;
        $returnTo = $stateAttempt
            ? (string) $stateAttempt->return_to
            : ($knownAttempt ? (string) $knownAttempt->return_to : 'rokn://auth');

        if (! $stateAttempt && $knownAttempt) {
            // Expiry is terminal, but an unbound deep link is ignored by the
            // app when a newer browser callback exists. Preserve the original
            // PKCE attempt binding so this exact login ends immediately.
            return $this->redirectToApp(
                $returnTo,
                $this->callbackPayload($knownAttempt, ['error' => 'login_cancelled'])
            );
        }

        if (! $stateAttempt || ! hash_equals((string) $stateAttempt->provider, $provider)) {
            return $this->redirectToApp($returnTo, ['error' => 'login_cancelled']);
        }

        if (! $request->filled('code')) {
            // A valid provider cancellation is terminal for this browser
            // attempt. Consume its state so a copied callback cannot be reused.
            $this->attempts->consumeState($state, $provider);
            $providerError = strtolower(trim((string) $request->query('error', '')));

            return $this->redirectToApp($returnTo, $this->callbackPayload($stateAttempt, [
                'error' => in_array($providerError, ['access_denied', 'user_cancelled', 'cancelled'], true)
                    ? 'login_cancelled'
                    : 'provider_unavailable',
            ]));
        }

        try {
            $claimedState = $this->attempts->consumeState($state, $provider);
        } catch (\Throwable $exception) {
            report($exception);

            return $this->redirectToApp(
                $returnTo,
                $this->callbackPayload($stateAttempt, ['error' => 'provider_unavailable'])
            );
        }
        if (! $claimedState) {
            return $this->redirectToApp($returnTo, ['error' => 'login_cancelled']);
        }

        try {
            $code = (string) $request->query('code');
            $token = str_starts_with($state, 'kc.')
                ? app(StudentIdentityBroker::class)->exchange($code, $this->callbackUrl($provider))
                : $this->exchangeCode($provider, $code);
            $completionCode = Str::random(72);
            // Provider credentials remain encrypted at rest. Database-backed
            // attempts survive container changes between callback and app
            // completion while the one-time hashes remain non-replayable.
            $this->attempts->issueCompletion(
                $claimedState,
                $completionCode,
                Crypt::encryptString($token)
            );

            return $this->redirectToApp(
                $returnTo,
                $this->callbackPayload($claimedState, ['code' => $completionCode])
            );
        } catch (\Throwable $exception) {
            report($exception);
            // Authorization codes are one-time provider credentials. A timeout
            // can happen after the provider consumed the code, so replaying it
            // is never a sound recovery path. The app starts a fresh attempt.
            try {
                $this->attempts->failState($claimedState);
            } catch (\Throwable $stateException) {
                report($stateException);
            }

            return $this->redirectToApp(
                $returnTo,
                $this->callbackPayload($claimedState, ['error' => 'provider_unavailable'])
            );
        }
    }

    public function complete(Request $request, SocialLoginAction $login)
    {
        $reauthenticate = $request->routeIs('api.social.reauthenticate');
        $bearer = $reauthenticate ? $request->bearerToken() : null;
        if ($reauthenticate && ! $bearer) {
            return $this->responses->error('سجّل الدخول أولًا لإثبات هويتك', 401);
        }
        $reauthenticationHash = $bearer === null ? null : hash('sha256', $bearer);
        $validated = $request->validate([
            'code' => 'required|string|min:32|max:200',
            'code_verifier' => ['required', 'string', 'min:43', 'max:128', 'regex:/^[A-Za-z0-9._~-]+$/'],
            ...ClientDeviceInput::rules(),
        ]);

        // Inspect without consuming first. A wrong verifier must not be able to
        // burn the legitimate app's one-time completion code.
        $attempt = $this->attempts->inspectCompletion((string) $validated['code']);
        if (! $attempt) {
            return $this->loginExpired();
        }

        $googleAndroid = $attempt->provider === 'google'
            && $attempt->return_to === SocialOAuthAttemptService::GOOGLE_ANDROID;
        if ($googleAndroid ? ! $this->socialProviders->googleAndroidAvailable()
            : ! in_array($attempt->return_to, $this->allowedReturnUrls(), true)) {
            return $this->loginExpired();
        }

        if (! $this->browserProviders()->contains((string) $attempt->provider)) {
            // Corrupted or injected attempt records are unusable and should not
            // remain replayable. Verifier mismatches on a valid provider stay
            // non-consuming so an attacker cannot burn the real app's code.
            $this->attempts->consumeCompletion((string) $validated['code']);

            return $this->loginExpired();
        }

        $challenge = trim((string) $attempt->code_challenge);
        $verifier = trim((string) ($validated['code_verifier'] ?? ''));
        if ($challenge === '' || $verifier === '' || ! hash_equals($challenge, $this->pkceChallenge($verifier))) {
            return $this->responses->error("تعذر إكمال محاولة تسجيل الدخول\nابدأ من جديد", 422, null, ['code' => 'social_login_pkce_mismatch']);
        }

        if ($attempt->completion_consumed_at) {
            return $this->replayCompletedSession($attempt, $reauthenticationHash);
        }

        $owner = $reauthenticate ? auth('api')->user() : null;
        if ($reauthenticate && (! $owner instanceof User || ! $owner->isStudent())) {
            return $this->responses->error('سجّل الدخول أولًا لإثبات هويتك', 401);
        }
        if ($googleAndroid) {
            $request->validate(['id_token' => ['required', 'string', 'max:10000', 'regex:/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/D']]);
        } elseif (empty($attempt->encrypted_token)) {
            return $this->loginExpired();
        }

        $claimedAttempt = $this->attempts->claimCompletion((string) $validated['code']);
        if (! $claimedAttempt) {
            return $this->responses->error("جارٍ إكمال تسجيل الدخول\nحاول بعد قليل", 409, null, ['code' => 'social_login_in_progress']);
        }
        try {
            $providerToken = $googleAndroid
                ? (string) $request->input('id_token')
                : Crypt::decryptString((string) $claimedAttempt->encrypted_token);
        } catch (\Throwable $exception) {
            report($exception);
            $this->attempts->finalizeCompletion($claimedAttempt);

            return $this->loginExpired();
        }

        try {
            // Validate the provider and token from the claimed sign-in attempt.
            Validator::make([
                'provider' => $claimedAttempt->provider,
                'token' => $providerToken,
            ], [
                'provider' => ['required', 'string', Rule::in($this->socialProviders->available()->all())],
                'token' => 'required|string|max:10000',
            ])->validate();

            $response = SocialLoginResponse::make($login->login(
                SocialLoginCredentials::fromClaimedAttempt($claimedAttempt, $providerToken),
                ClientDeviceInput::fromValidated($request, $validated),
                RoknLocale::fromRequest($request),
                $owner instanceof User ? (int) $owner->id : null
            ), $request);
        } catch (\Throwable $exception) {
            $this->attempts->releaseCompletion($claimedAttempt);
            throw $exception;
        }

        if ($response->isSuccessful()) {
            try {
                $finalized = $this->attempts->finalizeCompletion(
                    $claimedAttempt,
                    Crypt::encryptString(json_encode([
                        'status' => $response->status(),
                        'body' => $response->getData(true),
                        'reauthentication_hash' => $reauthenticationHash,
                    ], JSON_THROW_ON_ERROR))
                );
                if (! $finalized) {
                    $this->devices->revokeUndeliveredSession((string) data_get(
                        $response->getData(true),
                        'data.api_token',
                        ''
                    ));

                    return $this->responses->error("جارٍ إكمال تسجيل الدخول\nحاول بعد قليل", 409, null, ['code' => 'social_login_in_progress']);
                }
            } catch (\Throwable $exception) {
                // Identity verification and token issuance already succeeded.
                // A replay-snapshot write is recovery infrastructure; it must
                // not replace the live successful response with a 500 and make
                // the app report that it could not save the login.
                report($exception);
                try {
                    $this->attempts->releaseCompletion($claimedAttempt);
                } catch (\Throwable $releaseException) {
                    report($releaseException);
                }
            }
        } else {
            // Provider or database outages remain safely retryable with the
            // same one-time code. A short processing claim still prevents two
            // concurrent requests from creating parallel app sessions.
            $this->attempts->releaseCompletion($claimedAttempt);
        }

        return $response;
    }

    private function replayCompletedSession(SocialOAuthAttempt $attempt, ?string $reauthenticationHash)
    {
        if (empty($attempt->encrypted_session_response)) {
            return $this->loginExpired();
        }

        try {
            $replay = json_decode(
                Crypt::decryptString((string) $attempt->encrypted_session_response),
                true,
                32,
                JSON_THROW_ON_ERROR
            );
            if (! hash_equals((string) ($replay['reauthentication_hash'] ?? ''), (string) $reauthenticationHash)) {
                return $this->loginExpired();
            }
            $body = is_array($replay['body'] ?? null) ? $replay['body'] : null;
            $status = (int) ($replay['status'] ?? 0);
            if ($body === null || $status < 200 || $status >= 300) {
                throw new RuntimeException('Invalid stored social session response.');
            }

            $plainToken = trim((string) data_get($body, 'data.api_token', ''));
            $userId = (int) data_get($body, 'data.user.id', 0);
            if ($plainToken === '' || $userId <= 0) {
                throw new RuntimeException('Stored social session is missing its identity binding.');
            }

            $sessionExists = ApiToken::query()
                ->where('user_id', $userId)
                ->where('token', hash('sha256', $plainToken))
                ->whereHasNotExpired()
                ->exists();
            $activeUserExists = User::query()
                ->whereKey($userId)
                ->where('active', true)
                ->students()
                ->exists();
            if (! $sessionExists || ! $activeUserExists) {
                throw new RuntimeException('Stored social session has been revoked.');
            }

            return response()->json($body, $status)->header('Cache-Control', 'no-store');
        } catch (\Throwable $exception) {
            report($exception);

            return $this->loginExpired();
        }
    }

    private function loginExpired(): JsonResponse
    {
        return $this->responses->error(
            "انتهت محاولة تسجيل الدخول\nابدأ مرة أخرى",
            410,
            null,
            ['code' => 'social_login_expired']
        );
    }

    private function authorizationUrl(string $provider, string $state, ?string $nonce = null): string
    {
        $redirectUri = $this->callbackUrl($provider);
        if ($provider !== 'tiktok') {
            // The mobile attempt binds its own state across the browser and the app.
            $parameters = ['state' => $state];
            if ($provider === 'google') {
                $this->requireValue((string) $nonce, 'Google OAuth nonce');
                $parameters += ['nonce' => $nonce, 'prompt' => 'select_account'];
            }

            return $this->browserProvider($provider)->with($parameters)->redirect()->getTargetUrl();
        }

        $clientKey = (string) config('services.tiktok.client_key');
        $this->requireValue($clientKey, 'TikTok client key');

        return 'https://www.tiktok.com/v2/auth/authorize/?'.http_build_query([
            'client_key' => $clientKey,
            'redirect_uri' => $redirectUri,
            'response_type' => 'code',
            'scope' => 'user.info.basic',
            'state' => $state,
        ]);
    }

    private function browserProvider(string $name): AbstractProvider
    {
        $clientId = (string) config("services.$name.client_id");
        $this->requireValue($clientId, "$name client ID");
        $credentials = [request(), $clientId, (string) config("services.$name.client_secret"), $this->callbackUrl($name)];
        $provider = $name === 'google'
            ? new GoogleProvider(...$credentials)
            : (new FacebookProvider(...$credentials))->usingGraphVersion($this->facebookGraphVersion())->setScopes(['email', 'public_profile']);

        return $provider->stateless()->setHttpClient(OAuthHttpClient::make($this->requestTimeout()));
    }

    private function exchangeCode(string $provider, string $code): string
    {
        $redirectUri = $this->callbackUrl($provider);
        if ($provider !== 'tiktok') {
            $tokens = $this->browserProvider($provider)->getAccessTokenResponse($code);

            return $this->token($tokens[$provider === 'google' ? 'id_token' : 'access_token'] ?? null);
        }

        $response = Http::asForm()->timeout($this->requestTimeout())->post('https://open.tiktokapis.com/v2/oauth/token/', [
            'client_key' => config('services.tiktok.client_key'),
            'client_secret' => config('services.tiktok.client_secret'),
            'code' => $code,
            'grant_type' => 'authorization_code',
            'redirect_uri' => $redirectUri,
        ])->throw();

        return $this->token($response->json('access_token'));
    }

    private function redirectToApp(string $returnTo, array $query): RedirectResponse
    {
        $separator = str_contains($returnTo, '?') ? '&' : '?';

        return redirect()->away($returnTo.$separator.http_build_query($query));
    }

    /** Bind a mobile callback to the PKCE flow that created it. */
    private function callbackPayload(SocialOAuthAttempt $attempt, array $query): array
    {
        $binding = trim((string) $attempt->code_challenge);
        if ($binding !== '') {
            $query['attempt'] = $binding;
        }

        return $query;
    }

    private function callbackUrl(string $provider): string
    {
        return $this->socialProviders->browserCallbackUrl($provider);
    }

    private function allowedReturnUrls(): array
    {
        $urls = config('social_auth.return_urls', []);

        if (! is_array($urls)) {
            return [];
        }

        return array_values(array_unique(array_filter(array_map(
            static fn ($value): string => trim((string) $value),
            $urls
        ), static fn (string $value): bool => $value === 'rokn://auth')));
    }

    private function facebookGraphVersion(): string
    {
        $version = FacebookGraphVersion::normalize(config('services.facebook.graph_version'));
        if ($version === null) {
            throw new RuntimeException('Invalid Facebook Graph API version.');
        }

        return $version;
    }

    private function requestTimeout(): int
    {
        return max(3, min(30, (int) config('social_auth.timeout_seconds', 10)));
    }

    private function provider(string $provider): string
    {
        $provider = strtolower(trim($provider));
        abort_unless($this->browserProviders()->contains($provider), 404);

        return $provider;
    }

    /** @return Collection<int, string> */
    private function browserProviders(): Collection
    {
        return $this->socialProviders->browserDeclared();
    }

    private function token(mixed $value): string
    {
        $token = is_string($value) ? trim($value) : '';
        if ($token === '') {
            throw new RuntimeException('The provider did not return an identity token.');
        }

        return $token;
    }

    private function requireValue(string $value, string $name): void
    {
        if (trim($value) === '') {
            throw new RuntimeException($name.' is not configured.');
        }
    }

    private function pkceChallenge(string $verifier): string
    {
        return Base64UrlSafe::encodeUnpadded(hash('sha256', $verifier, true));
    }
}
