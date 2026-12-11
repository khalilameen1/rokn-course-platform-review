<?php

declare(strict_types=1);

namespace App\Services;

use App\Auth\AdminPermissionMatrix;
use App\Models\InternalSignal;
use App\Models\User;
use App\Support\AdminAuditChangeRecorder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;

/**
 * Clears a staff account's authenticator enrolment so it must enrol again at
 * the next dashboard request.
 *
 * Mirrors Laravel Fortify's DisableTwoFactorAuthentication (secret, recovery
 * codes and confirmation are cleared together). The remember-me token is also
 * rotated so a lost device cannot resume a remembered session; the existing
 * RequireAdminMfa check already rejects sessions bound to the old secret.
 */
final class AdminMfaResetService
{
    public function __construct(
        private readonly InternalSignalService $signals,
        private readonly DisableTwoFactorAuthentication $disable,
    ) {}

    /** @return bool Whether an enrolment existed before the reset. */
    public function reset(User $target, ?User $actor = null): bool
    {
        return DB::transaction(function () use ($target, $actor): bool {
            /** @var User $locked */
            $locked = User::query()->lockForUpdate()->findOrFail($target->getKey());
            if ($actor !== null) {
                $permissions = app(AdminPermissionMatrix::class);
                abort_unless(! $actor->is($locked)
                    && $permissions->allowsCapability($actor, AdminPermissionMatrix::ACCOUNT_CREDENTIALS)
                    && $permissions->canManageContentStaff($actor, $locked), 403);
            }
            if (! in_array(strtolower(trim((string) $locked->role)), ['admin', 'moderator'], true)) {
                throw new \DomainException('Only dashboard staff accounts have dashboard MFA.');
            }
            $hadEnrolment = $locked->two_factor_confirmed_at !== null
                || trim((string) $locked->getRawOriginal('two_factor_secret')) !== '';

            ($this->disable)($locked);
            $locked->forceFill([
                'two_factor_last_used_step' => null,
                'remember_token' => Str::random(60),
            ])->save();

            if ($hadEnrolment) {
                AdminAuditChangeRecorder::recordStaffSecurityAction($locked, 'mfa_reset');
                $this->signals->record(InternalSignal::ADMIN_MFA_RESET, (string) Str::uuid(),
                    ['email' => $locked->email], 'user', $locked->id);
            }

            return $hadEnrolment;
        }, 3);
    }
}
