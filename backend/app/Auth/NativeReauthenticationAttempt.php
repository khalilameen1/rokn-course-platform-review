<?php

declare(strict_types=1);

namespace App\Auth;

final readonly class NativeReauthenticationAttempt
{
    private function __construct(public string $digest, public string $previousTokenDigest) {}

    public static function forApple(
        #[\SensitiveParameter] string $bearer,
        #[\SensitiveParameter] string $identityToken,
        #[\SensitiveParameter] string $nonce,
        #[\SensitiveParameter] string $authorizationCode
    ): self {
        $previousTokenDigest = hash('sha256', $bearer);

        return new self(hash('sha256', json_encode([
            $previousTokenDigest, $identityToken, $nonce, $authorizationCode,
        ], JSON_THROW_ON_ERROR)), $previousTokenDigest);
    }
}
