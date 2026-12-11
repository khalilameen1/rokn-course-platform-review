<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Auth\TwoFactorAuthenticationProvider;
use PragmaRX\Google2FA\Exceptions\IncompatibleWithGoogleAuthenticatorException;
use Tests\TestCase;

final class TwoFactorAuthenticationProviderTest extends TestCase
{
    /** RFC 6238 SHA-1 reference vector truncated to six digits. */
    private const RFC_6238_SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    public function test_rfc_reference_vector_matches(): void
    {
        $provider = app(TwoFactorAuthenticationProvider::class);

        self::assertSame(1, $provider->verifyStep(self::RFC_6238_SECRET, '287082', null, 59));
        self::assertSame(1, $provider->verifyStep(self::RFC_6238_SECRET, ' 287082 ', null, 59));
    }

    public function test_a_step_at_or_before_the_last_used_one_is_refused(): void
    {
        $provider = app(TwoFactorAuthenticationProvider::class);

        self::assertNull($provider->verifyStep(self::RFC_6238_SECRET, '287082', 1, 59));
        self::assertNull($provider->verifyStep(self::RFC_6238_SECRET, '287082', 5, 59));
        self::assertSame(1, $provider->verifyStep(self::RFC_6238_SECRET, '287082', 0, 59));
    }

    public function test_window_accepts_adjacent_steps_only(): void
    {
        $provider = app(TwoFactorAuthenticationProvider::class);

        self::assertSame(1, $provider->verifyStep(self::RFC_6238_SECRET, '287082', null, 89), 'one step late');
        self::assertSame(1, $provider->verifyStep(self::RFC_6238_SECRET, '287082', null, 29), 'one step early');
        self::assertNull($provider->verifyStep(self::RFC_6238_SECRET, '287082', null, 119), 'two steps late');

        config(['admin_security.totp_window' => 0]);
        self::assertNull($provider->verifyStep(self::RFC_6238_SECRET, '287082', null, 89));
        self::assertSame(1, $provider->verifyStep(self::RFC_6238_SECRET, '287082', null, 59));
    }

    public function test_malformed_codes_never_match(): void
    {
        $provider = app(TwoFactorAuthenticationProvider::class);

        self::assertNull($provider->verifyStep(self::RFC_6238_SECRET, '28708', null, 59));
        self::assertNull($provider->verifyStep(self::RFC_6238_SECRET, '2870821', null, 59));
        self::assertNull($provider->verifyStep(self::RFC_6238_SECRET, '28708a', null, 59));
        self::assertNull($provider->verifyStep(self::RFC_6238_SECRET, '000000', null, 59));
    }

    public function test_new_secrets_and_qr_url_match_authenticator_requirements(): void
    {
        $provider = app(TwoFactorAuthenticationProvider::class);
        $secret = $provider->generateSecretKey();

        self::assertMatchesRegularExpression('/^[A-Z2-7]{32}$/D', $secret);
        self::assertStringContainsString(
            'otpauth://totp/Rokn:admin%40rokn.test?secret='.$secret.'&issuer=Rokn&algorithm=SHA1&digits=6&period=30',
            $provider->qrCodeUrl('Rokn', 'admin@rokn.test', $secret)
        );
    }

    public function test_unusable_secret_surfaces_as_an_exception_for_the_caller_to_report(): void
    {
        $this->expectException(IncompatibleWithGoogleAuthenticatorException::class);

        app(TwoFactorAuthenticationProvider::class)->verifyStep('NOTBASE32', '287082', null, 59);
    }
}
