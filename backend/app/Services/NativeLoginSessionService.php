<?php

declare(strict_types=1);

namespace App\Services;

use App\Auth\NativeReauthenticationAttempt;
use App\Auth\SocialLoginResult;
use App\Models\ApiToken;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use LogicException;

/** Device policy and native bearer issuance share one learner lock. */
final class NativeLoginSessionService
{
    public function __construct(
        private readonly DeviceLoginService $devices,
        private readonly NativeSessionRotationService $rotation
    ) {}

    public function recoverReauthentication(NativeReauthenticationAttempt $attempt): ?SocialLoginResult
    {
        $session = ApiToken::query()->with('user')
            ->where('reauthentication_attempt_hash', $attempt->digest)
            ->whereHasNotExpired()
            ->where('issued_at', '>=', now()->subMinutes(5))
            ->first();
        $owner = $session?->user;
        $credentials = $session?->reauthentication_response;
        if (! $session || $session->accessHasExpired() || ! $owner instanceof User
            || ! $owner->active || ! $owner->isStudent() || ! $credentials
            || ! hash_equals($session->token, hash('sha256', $credentials['api_token']))) {
            return null;
        }

        return SocialLoginResult::authenticated(
            user: $owner,
            provider: 'apple',
            apiToken: $credentials['api_token'],
            deviceToken: $owner->deviceTokens()->latest()->value('device_token'),
            welcomeBonusGranted: 0,
            sessionCredentials: $credentials
        );
    }

    /**
     * Receive the account returned by SocialAccountBindingService. The caller
     * owns the transaction and, for browser login, the OAuth completion claim.
     * Provider/subject come from the verified binding, never raw request input.
     * HTTP request objects and provider credentials never enter this owner.
     *
     * @param  array{device_id?:?string,platform?:?string,device_class?:?string,app_version?:?string,app_build?:?string,rotating_session?:bool}  $metadata
     * @return array{access:array,api_token:?string,credentials?:array{api_token:string,refresh_token:string,access_expires_at:string}}
     */
    public function issueWithinTransaction(
        int $userId,
        string $provider,
        string $providerUserId,
        array $metadata,
        ?NativeReauthenticationAttempt $reauthentication = null,
        ?string $brokerSession = null
    ): array {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Native session issuance must share the login-completion transaction.');
        }

        $user = User::withTrashed()->whereKey($userId)->lockForUpdate()->first();
        if (! $user || $user->trashed() || ! (bool) $user->active) {
            return [
                'access' => [
                    'allowed' => false,
                    'code' => 'account_disabled',
                    'message' => "حسابك غير مفعّل\nتواصل مع الدعم",
                ],
                'api_token' => null,
            ];
        }
        if (! $user->isStudent()) {
            return [
                'access' => [
                    'allowed' => false,
                    'code' => $user->isDashboardStaff() ? 'staff_sign_in_required' : 'social_account_conflict',
                    'message' => $user->isDashboardStaff()
                        ? 'استخدم لوحة التحكم لتسجيل الدخول بحساب الفريق'
                        : "هذا الحساب مرتبط بهوية أخرى\nتواصل مع الدعم إذا استمرت المشكلة",
                ],
                'api_token' => null,
            ];
        }

        if ($reauthentication !== null) {
            $previous = $user->apiTokens()->whereKey($reauthentication->previousTokenDigest)
                ->whereHasNotExpired()->lockForUpdate()->first();
            if (! $previous || $previous->accessHasExpired()) {
                return ['access' => [
                    'allowed' => false,
                    'status' => 409,
                    'code' => 'social_login_in_progress',
                    'message' => 'أعد محاولة تأكيد الحساب',
                ], 'api_token' => null];
            }
        }

        $access = $this->devices->checkDeviceAccess($user, $metadata['device_id'] ?? null);
        if (! $access['allowed']) {
            return ['access' => $access, 'api_token' => null];
        }

        if ($brokerSession !== null && ! $this->devices->claimBrokerSession($brokerSession)) {
            return ['access' => ['allowed' => false, 'status' => 410, 'code' => 'social_login_expired',
                'message' => 'انتهت محاولة تسجيل الدخول'], 'api_token' => null];
        }

        $this->devices->applyDeviceAction(
            $user,
            (string) $access['action'],
            (string) $access['device_id']
        );
        $token = $user->generateApiToken($provider, $providerUserId, $metadata, $brokerSession);
        $this->devices->enforceActiveSessionLimit($user, $token);

        $result = ['access' => $access, 'api_token' => $token];
        if ($metadata['rotating_session'] ?? false) {
            $result['credentials'] = $this->rotation->enable($user, $token);
        }
        if ($reauthentication !== null) {
            $session = $user->apiTokens()->whereKey(hash('sha256', $token))->firstOrFail();
            $session->forceFill([
                'reauthentication_attempt_hash' => $reauthentication->digest,
                'reauthentication_response' => $result['credentials'] ?? ['api_token' => $token],
            ])->save();
        }

        return $result;
    }
}
