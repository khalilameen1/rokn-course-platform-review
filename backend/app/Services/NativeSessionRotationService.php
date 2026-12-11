<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ApiToken;
use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Rotate credentials in the existing device-session row. */
final readonly class NativeSessionRotationService
{
    public const CONTRACT = 'rotating-v1';

    private const ACCESS_MINUTES = 15;

    public function __construct(private DeviceLoginService $devices) {}

    /** @return array{api_token:string, refresh_token:string, access_expires_at:string} */
    public function enable(User $owner, #[\SensitiveParameter] string $bearer): array
    {
        $session = $owner->apiTokens()->whereKey(hash('sha256', $bearer))->firstOrFail();

        return $this->issue($session, $bearer, null);
    }

    /** @return array{api_token:string, refresh_token:string, access_expires_at:string}|null */
    public function refresh(#[\SensitiveParameter] string $credential, #[\SensitiveParameter] string $exchangeId): ?array
    {
        return $this->withSession($credential, function (User $owner, ApiToken $session, int $generation) use ($exchangeId): ?array {
            if (! $owner->isStudent()) {
                $this->devices->revokeDeviceSession($owner, (string) $session->session_id, $session);

                return null;
            }
            if ($generation === $session->refresh_generation) {
                return $this->issue($session, $owner->generateTokenString(), $exchangeId);
            }

            if ($generation === $session->refresh_generation - 1 && $session->refresh_exchange_hash !== null
                && hash_equals($session->refresh_exchange_hash, hash('sha256', $exchangeId))
                && $session->refresh_exchange_response !== null) {
                // The client persists the exchange ID before asking to rotate.
                // A lost response can recover that exact exchange, once only
                // in the chain, without accepting a new use of the old token.
                return json_decode(Crypt::decryptString($session->refresh_exchange_response), true, flags: JSON_THROW_ON_ERROR);
            }

            if ($generation < $session->refresh_generation) {
                $this->devices->revokeDeviceSession($owner, (string) $session->session_id, $session);
            }

            return null;
        });
    }

    public function revoke(#[\SensitiveParameter] string $credential): void
    {
        $this->withSession($credential, function (User $owner, ApiToken $session, int $generation): void {
            if ($generation <= $session->refresh_generation) {
                $this->devices->revokeDeviceSession($owner, (string) $session->session_id, $session);
            }
        });
    }

    /** @return array{api_token:string, refresh_token:string, access_expires_at:string} */
    private function issue(ApiToken $session, #[\SensitiveParameter] string $bearer, #[\SensitiveParameter] ?string $exchangeId): array
    {
        $generation = ((int) $session->refresh_generation) + 1;
        $expiresAt = now()->addMinutes(self::ACCESS_MINUTES)->min($session->expired_at);
        $result = [
            'api_token' => $bearer,
            'refresh_token' => Crypt::encryptString(self::CONTRACT.'|'.$session->session_id.'|'.$generation),
            'access_expires_at' => $expiresAt->toIso8601String(),
        ];

        // Do not modify issued_at: it remains evidence of the last provider
        // login, which account deletion uses as a step-up check.
        $session->forceFill([
            'token' => hash('sha256', $bearer),
            'access_expires_at' => $expiresAt,
            'refresh_generation' => $generation,
            'refresh_exchange_hash' => $exchangeId === null ? null : hash('sha256', $exchangeId),
            'refresh_exchange_response' => $exchangeId === null ? null : Crypt::encryptString(json_encode($result, JSON_THROW_ON_ERROR)),
            'last_used_at' => now(),
            'reauthentication_attempt_hash' => null,
            'reauthentication_response' => null,
        ])->save();

        return $result;
    }

    /**
     * @template T
     *
     * @param  callable(User, ApiToken, int): T  $operation
     * @return T|null
     */
    private function withSession(#[\SensitiveParameter] string $credential, callable $operation): mixed
    {
        try {
            $claims = explode('|', Crypt::decryptString($credential));
        } catch (DecryptException) {
            return null;
        }
        if (count($claims) !== 3 || $claims[0] !== self::CONTRACT || ! Str::isUuid($claims[1])
            || preg_match('/\A[1-9]\d{0,8}\z/D', $claims[2]) !== 1) {
            return null;
        }
        [, $sessionId, $generation] = $claims;
        $ownerId = ApiToken::query()->where('session_id', $sessionId)->value('user_id');
        if ($ownerId === null) {
            return null;
        }

        return DB::transaction(function () use ($ownerId, $sessionId, $generation, $operation): mixed {
            $owner = User::query()->lockForUpdate()->find($ownerId);
            if (! $owner || ! $owner->active) {
                return null;
            }
            $session = $owner->apiTokens()->where('session_id', $sessionId)
                ->whereHasNotExpired()->lockForUpdate()->first();
            if (! $session || $session->refresh_generation === null) {
                return null;
            }

            return $operation($owner, $session, (int) $generation);
        }, 3);
    }
}
