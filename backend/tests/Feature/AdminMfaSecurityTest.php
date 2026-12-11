<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Auth\TwoFactorAuthenticationProvider;
use App\Models\User;
use App\Services\AdminMfaService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Laravel\Fortify\RecoveryCode;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

final class AdminMfaSecurityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->nullable();
            $table->string('email')->unique();
            $table->string('phone')->nullable();
            $table->string('password');
            $table->string('role')->default('admin');
            $table->boolean('active')->default(true);
            $table->text('two_factor_secret')->nullable();
            $table->timestamp('two_factor_confirmed_at')->nullable();
            $table->unsignedBigInteger('two_factor_last_used_step')->nullable();
            $table->text('two_factor_recovery_codes')->nullable();
            $table->rememberToken();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Schema::dropIfExists('users');
        parent::tearDown();
    }

    public function test_malformed_setup_input_is_not_flashed_back_to_the_session(): void
    {
        $response = $this->actingAs($this->admin())->post(route('admin.mfa.setup.confirm'), ['code' => 'invalid-mfa-setup-code'])
            ->assertRedirect()->assertSessionHasErrors('code');
        self::assertArrayNotHasKey('code', $response->getSession()->getOldInput());
    }

    public function test_admin_is_forced_through_setup_and_secret_is_encrypted_at_rest(): void
    {
        Carbon::setTestNow('2026-08-12 12:00:00');
        $admin = $this->admin();

        $this->actingAs($admin)
            ->get(route('admin.dashboard'))
            ->assertRedirect(route('admin.mfa.setup'));

        $page = $this->get(route('admin.mfa.setup'))->assertOk();
        self::assertNull($admin->fresh()->two_factor_secret);
        self::assertTrue($page->headers->hasCacheControlDirective('no-store'));
        self::assertTrue($page->headers->hasCacheControlDirective('private'));

        $secret = Crypt::decryptString((string) session('admin_mfa_setup_secret_ciphertext'));
        self::assertNotSame('', $secret);
        $code = app(Google2FA::class)->getCurrentOtp($secret);

        $this->post(route('admin.mfa.setup.confirm'), ['code' => $code])
            ->assertRedirect(route('admin.mfa.backup-codes'))
            ->assertHeader('Cache-Control', 'no-store, private');

        $fresh = $admin->fresh();
        self::assertSame($secret, app(AdminMfaService::class)->secret($fresh));
        self::assertNotSame($secret, DB::table('users')->where('id', $admin->id)->value('two_factor_secret'));
        self::assertContains('two_factor_secret', $fresh->getHidden());
        self::assertArrayNotHasKey('two_factor_secret', $fresh->setAppends([])->toArray());

        $plainCodes = json_decode(
            Crypt::decryptString((string) session('admin_mfa_new_recovery_codes_ciphertext')),
            true,
            8,
            JSON_THROW_ON_ERROR
        );
        self::assertCount(8, $plainCodes);
        self::assertSame($plainCodes, $fresh->recoveryCodes());
        self::assertStringNotContainsString($plainCodes[0], $fresh->two_factor_recovery_codes);

        // actingAs keeps the same in-memory model across test requests; a real
        // browser request reloads it from the session provider.
        $this->actingAs($admin->fresh());
        $page = $this->get(route('admin.mfa.backup-codes'))->assertOk()->assertSee($plainCodes[0]);
        self::assertTrue($page->headers->hasCacheControlDirective('no-store'));
        self::assertTrue($page->headers->hasCacheControlDirective('private'));

        $this->get(route('admin.mfa.backup-codes'))
            ->assertRedirect(route('admin.dashboard'));
    }

    public function test_enrolment_confirmed_in_another_session_is_not_overwritten(): void
    {
        Carbon::setTestNow('2026-08-12 12:00:00');
        $admin = $this->admin();
        $this->actingAs($admin)->get(route('admin.mfa.setup'))->assertOk();
        $pendingSecret = Crypt::decryptString((string) session('admin_mfa_setup_secret_ciphertext'));

        // Another browser tab finished enrolment with its own secret first.
        $otherSecret = app(TwoFactorAuthenticationProvider::class)->generateSecretKey();
        $admin->newQuery()->whereKey($admin->id)->first()->forceFill([
            'two_factor_secret' => Crypt::encrypt($otherSecret),
            'two_factor_confirmed_at' => now(),
        ])->save();

        $this->post(route('admin.mfa.setup.confirm'), ['code' => app(Google2FA::class)->getCurrentOtp($pendingSecret)])
            ->assertStatus(409);

        self::assertSame($otherSecret, app(AdminMfaService::class)->secret($admin->fresh()));
        self::assertNull($admin->fresh()->two_factor_last_used_step);
        self::assertNull(session('admin_mfa_new_recovery_codes_ciphertext'));
    }

    public function test_recovery_code_is_single_use_and_invalid_responses_do_not_identify_code_type(): void
    {
        Carbon::setTestNow('2026-08-12 12:00:00');
        $provider = app(TwoFactorAuthenticationProvider::class);
        $secret = $provider->generateSecretKey();
        $recovery = [RecoveryCode::generate(), RecoveryCode::generate()];
        $admin = $this->admin([
            'two_factor_secret' => Crypt::encrypt($secret),
            'two_factor_confirmed_at' => now(),
            'two_factor_recovery_codes' => Crypt::encrypt(json_encode($recovery)),
        ]);

        $this->actingAs($admin)
            ->post(route('admin.mfa.challenge.verify'), ['code' => $recovery[0]])
            ->assertRedirect(route('admin.dashboard'))
            ->assertSessionHas('admin_mfa_secret_fingerprint', app(AdminMfaService::class)->secretFingerprint($secret));
        self::assertNotContains($recovery[0], $admin->fresh()->recoveryCodes());
        self::assertContains($recovery[1], $admin->fresh()->recoveryCodes());

        $this->forgetVerifiedSession();
        $failure = $this->post(route('admin.mfa.challenge.verify'), ['code' => $recovery[0]])
            ->assertRedirect()
            ->assertSessionHasErrors('code');

        self::assertSame(
            'The verification code is invalid or has already been used.',
            $failure->getSession()->get('errors')->first('code')
        );
        self::assertNotContains($recovery[0], $admin->fresh()->recoveryCodes());
        self::assertContains($recovery[1], $admin->fresh()->recoveryCodes());
    }

    public function test_totp_step_cannot_be_replayed_across_sessions(): void
    {
        Carbon::setTestNow('2026-08-12 12:00:00');
        $secret = app(TwoFactorAuthenticationProvider::class)->generateSecretKey();
        $admin = $this->admin([
            'two_factor_secret' => Crypt::encrypt($secret),
            'two_factor_confirmed_at' => now(),
            'two_factor_recovery_codes' => Crypt::encrypt('[]'),
        ]);
        $code = app(Google2FA::class)->getCurrentOtp($secret);

        $this->actingAs($admin)
            ->post(route('admin.mfa.challenge.verify'), ['code' => $code])
            ->assertRedirect(route('admin.dashboard'))
            ->assertSessionHas('admin_mfa_secret_fingerprint', app(AdminMfaService::class)->secretFingerprint($secret));

        $usedStep = $admin->fresh()->two_factor_last_used_step;
        self::assertNotNull($usedStep);
        $this->forgetVerifiedSession();

        $this->post(route('admin.mfa.challenge.verify'), ['code' => $code])
            ->assertRedirect()
            ->assertSessionHasErrors('code');
        self::assertSame($usedStep, $admin->fresh()->two_factor_last_used_step);
    }

    public function test_malformed_challenge_input_is_not_flashed_back_to_the_session(): void
    {
        $secret = app(TwoFactorAuthenticationProvider::class)->generateSecretKey();
        $admin = $this->admin([
            'two_factor_secret' => Crypt::encrypt($secret),
            'two_factor_confirmed_at' => now(),
            'two_factor_recovery_codes' => Crypt::encrypt('[]'),
        ]);
        $submitted = str_repeat('RECOVERY', 8);

        $response = $this->actingAs($admin)
            ->post(route('admin.mfa.challenge.verify'), ['code' => $submitted])
            ->assertRedirect()
            ->assertSessionHasErrors('code');

        self::assertArrayNotHasKey('code', $response->getSession()->getOldInput());
        self::assertStringNotContainsString($submitted, serialize($response->getSession()->all()));
    }

    public function test_locked_challenge_returns_the_verified_enrollment_fingerprint(): void
    {
        Carbon::setTestNow('2026-08-12 12:00:00');
        $secret = app(TwoFactorAuthenticationProvider::class)->generateSecretKey();
        $admin = $this->admin([
            'two_factor_secret' => Crypt::encrypt($secret),
            'two_factor_confirmed_at' => now(),
        ]);
        $mfa = app(AdminMfaService::class);
        $code = app(Google2FA::class)->getCurrentOtp($secret);

        $fingerprint = $mfa->verifyChallenge($admin, $code);

        self::assertSame($mfa->secretFingerprint($secret), $fingerprint);
        self::assertNull($mfa->verifyChallenge($admin, $code));
    }

    public function test_suspension_before_verification_leaves_the_staff_proof_unused(): void
    {
        Carbon::setTestNow('2026-08-12 12:00:00');
        $secret = app(TwoFactorAuthenticationProvider::class)->generateSecretKey();
        $admin = $this->admin([
            'two_factor_secret' => Crypt::encrypt($secret),
            'two_factor_confirmed_at' => now(),
        ]);
        User::query()->whereKey($admin->id)->update(['active' => false]);

        $mfa = app(AdminMfaService::class);
        self::assertNull($mfa->verifyChallenge($admin, app(Google2FA::class)->getCurrentOtp($secret)));
        self::assertNull($admin->fresh()->two_factor_last_used_step);
    }

    private function admin(array $overrides = []): User
    {
        $admin = User::query()->forceCreate(array_merge([
            'name' => 'Rokn Admin',
            'email' => 'admin@rokn.test',
            'password' => Hash::make('correct horse battery staple'),
            'role' => 'admin',
            'active' => true,
        ], $overrides));

        return $admin;
    }

    private function forgetVerifiedSession(): void
    {
        session()->forget([
            'admin_mfa_verified_user_id',
            'admin_mfa_verified_at',
            'admin_mfa_secret_fingerprint',
        ]);
    }
}
