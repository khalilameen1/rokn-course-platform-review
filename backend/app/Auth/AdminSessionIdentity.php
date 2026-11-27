<?php

declare(strict_types=1);

namespace App\Auth;

use App\Models\User;
use Illuminate\Http\Request;

final class AdminSessionIdentity
{
    public const SESSION_KEY = 'dashboard_auth_identity';

    public function pinPasswordSession(Request $request, User $user): void
    {
        $request->session()->put(self::SESSION_KEY, $this->fingerprint($user));
        $request->session()->forget([
            'admin_mfa_verified_user_id',
            'admin_mfa_verified_at',
            'admin_mfa_secret_fingerprint',
            'admin_mfa_setup_secret_ciphertext',
            'admin_mfa_setup_user_id',
            'admin_mfa_setup_started_at',
            'admin_mfa_new_recovery_codes_ciphertext',
        ]);
    }

    public function fingerprint(User $user): string
    {
        $identity = implode('|', [
            (string) $user->getAuthIdentifier(),
            strtolower(trim((string) $user->getRawOriginal('email'))),
            (string) $user->getAuthPassword(),
            strtolower(trim((string) $user->getRawOriginal('role'))),
            (bool) $user->getRawOriginal('active') ? '1' : '0',
        ]);

        return hash_hmac('sha256', $identity, (string) config('app.key'));
    }
}
