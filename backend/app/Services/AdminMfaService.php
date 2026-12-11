<?php

declare(strict_types=1);

namespace App\Services;

use App\Auth\TwoFactorAuthenticationProvider;
use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication;
use Laravel\Fortify\Actions\GenerateNewRecoveryCodes;

/** Fortify enrolment and recovery, serialized by the staff account row. */
final readonly class AdminMfaService
{
    public function __construct(
        private TwoFactorAuthenticationProvider $provider,
        private GenerateNewRecoveryCodes $generateRecoveryCodes,
        private ConfirmTwoFactorAuthentication $confirm,
    ) {}

    /** @return list<string>|null */
    public function confirmEnrolment(User $user, string $secret, string $code): ?array
    {
        try {
            return DB::transaction(function () use ($user, $secret, $code): ?array {
                $locked = User::query()->lockForUpdate()->findOrFail($user->getKey());
                if (! $locked->isActiveDashboardStaff()) {
                    return null;
                }
                abort_if($locked->hasEnabledTwoFactorAuthentication(), 409, 'MFA is already configured.');
                $step = $this->provider->verifyStep($secret, $code);
                if ($step === null) {
                    return null;
                }
                // Keep pending enrolment in the browser session until proof succeeds.
                $locked->forceFill([
                    'two_factor_secret' => Crypt::encrypt($secret),
                    'two_factor_last_used_step' => $step,
                ]);
                ($this->confirm)($locked, $code);
                ($this->generateRecoveryCodes)($locked);

                return $locked->recoveryCodes();
            });
        } catch (ValidationException) {
            return null;
        }
    }

    public function secret(User $user): string
    {
        return $user->two_factor_secret === null ? '' : (string) Crypt::decrypt($user->two_factor_secret);
    }

    public function secretFingerprint(string $secret): string
    {
        return hash_hmac('sha256', 'admin-mfa:'.$secret, (string) config('app.key'));
    }

    /** Return the fingerprint of the enrollment that accepted the proof. */
    public function verifyChallenge(User $user, string $code): ?string
    {
        try {
            return DB::transaction(function () use ($user, $code): ?string {
                $locked = User::query()->lockForUpdate()->find($user->getKey());
                if (! $locked || ! $locked->isActiveDashboardStaff() || ! $locked->hasEnabledTwoFactorAuthentication()) {
                    return null;
                }
                $secret = $this->secret($locked);
                if ($secret === '') {
                    return null;
                }
                $fingerprint = $this->secretFingerprint($secret);
                if (preg_match('/^[0-9]{6}$/D', $code) === 1) {
                    $step = $this->provider->verifyStep($secret, $code, $locked->two_factor_last_used_step);
                    if ($step === null) {
                        return null;
                    }
                    $locked->forceFill(['two_factor_last_used_step' => $step])->save();

                    return $fingerprint;
                }
                $recovery = collect($locked->recoveryCodes())
                    ->first(static fn (string $candidate): bool => hash_equals($candidate, $code));
                if ($recovery === null) {
                    return null;
                }
                $locked->replaceRecoveryCode($recovery);

                return $fingerprint;
            });
        } catch (\Throwable $exception) {
            report($exception);

            return null;
        }
    }
}
