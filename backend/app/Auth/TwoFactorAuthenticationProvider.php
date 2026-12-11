<?php

declare(strict_types=1);

namespace App\Auth;

use Laravel\Fortify\TwoFactorAuthenticationProvider as FortifyProvider;
use PragmaRX\Google2FA\Exceptions\Google2FAException;

/** Enforces one-time TOTP use under the staff account's database lock. */
final class TwoFactorAuthenticationProvider extends FortifyProvider
{
    public function generateSecretKey(int $secretLength = 32): string
    {
        return parent::generateSecretKey($secretLength);
    }

    public function verify($secret, $code): bool
    {
        return $this->verifyStep($secret, $code) !== null;
    }

    /**
     * Find the time step whose code matches, within the configured window.
     *
     * @param  int|null  $lastUsedStep  step already consumed for this secret; a match at or before it is refused
     * @param  int|null  $timestamp  Unix time to verify against; null means now
     * @return int|null the matched step, or null when nothing in the window matches
     *
     * @throws Google2FAException when the secret is not a usable Base32 key
     */
    public function verifyStep(string $secret, string $code, ?int $lastUsedStep = null, ?int $timestamp = null): ?int
    {
        $code = trim($code);
        if (preg_match('/^[0-9]{6}$/D', $code) !== 1) {
            return null;
        }

        $this->engine->setWindow(max(0, (int) config('admin_security.totp_window', 1)));
        $step = $timestamp === null ? null : intdiv($timestamp, $this->engine->getKeyRegeneration());

        // With a previous step the engine starts after it and reports the
        // matched step; -1 keeps that behaviour for a first-ever code.
        $matched = $this->engine->verifyKeyNewer($secret, $code, $lastUsedStep ?? -1, null, $step);

        return is_int($matched) ? $matched : null;
    }
}
