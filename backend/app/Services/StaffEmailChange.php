<?php

declare(strict_types=1);

namespace App\Services;

use App\Auth\AdminSessionIdentity;
use App\Models\User;
use App\Support\AdminAuditChangeRecorder;
use Filament\Auth\Notifications\NoticeOfEmailChangeRequest;
use Filament\Auth\Notifications\VerifyEmailChange;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final readonly class StaffEmailChange
{
    public function __construct(private AdminSessionIdentity $identity) {}

    /** Called with the staff row locked after checking the current password. */
    public function request(User $staff, string $email): void
    {
        if ($staff->email === $email) {
            return;
        }

        $this->ensureAvailable($staff, $email);
        $token = Str::random(64);
        $expires = now()->addHour();
        $params = ['staff' => $staff->id, 'token' => $token];
        $link = fn (string $action): string => URL::temporarySignedRoute('admin.account-email', $expires, $params + ['action' => $action]);
        Cache::put($this->key($staff), ['token' => hash('sha256', $token), 'email' => $email,
            'identity' => $this->identity->fingerprint($staff)], $expires);

        $verify = new VerifyEmailChange;
        $verify->url = $link('confirm');
        Notification::route('mail', $staff->email)->notify((new NoticeOfEmailChangeRequest($email, $link('cancel')))->afterCommit());
        Notification::route('mail', $email)->notify($verify->afterCommit());
        AdminAuditChangeRecorder::recordStaffSecurityAction($staff, 'email_change_requested');
    }

    public function resolve(int $staffId, string $token, bool $confirm): User
    {
        try {
            return DB::transaction(function () use ($staffId, $token, $confirm): User {
                $staff = User::query()->whereKey($staffId)->lockForUpdate()->firstOrFail();
                $pending = Cache::get($this->key($staff));
                abort_unless($staff->active && in_array($staff->role, ['admin', 'moderator'], true)
                    && is_array($pending) && hash_equals($pending['token'], hash('sha256', $token))
                    && hash_equals($pending['identity'], $this->identity->fingerprint($staff)), 410);
                if ($confirm) {
                    $this->ensureAvailable($staff, $pending['email']);
                    // The broker indexes reset links by email. Neither address
                    // may carry an outstanding token across reassignment.
                    Password::deleteToken($staff);
                    $staff->forceFill(['email' => $pending['email'], 'email_verified_at' => now()])->save();
                    Password::deleteToken($staff);
                }
                Cache::forget($this->key($staff));

                return $staff;
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['email' => 'البريد مستخدم في حساب آخر']);
        }
    }

    private function ensureAvailable(User $staff, string $email): void
    {
        if (User::withTrashed()->whereKeyNot($staff->id)->whereRaw('LOWER(email) = ?', [$email])->exists()) {
            throw ValidationException::withMessages(['email' => 'البريد مستخدم في حساب آخر']);
        }
    }

    private function key(User $staff): string
    {
        return 'staff-email-change:'.$staff->getKey();
    }
}
