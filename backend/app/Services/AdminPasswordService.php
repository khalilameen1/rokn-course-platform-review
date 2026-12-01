<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\InternalSignal;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

final class AdminPasswordService
{
    public function __construct(private readonly InternalSignalService $signals) {}

    /** @return Builder<User> */
    private function eligibleAccount(string $email): Builder
    {
        return User::query()
            ->whereRaw('LOWER(email) = ?', [Str::lower(trim($email))])
            ->where('active', true)
            ->whereRaw('LOWER(role) IN (?, ?)', ['admin', 'moderator']);
    }

    public function sendResetLink(string $email): void
    {
        $user = $this->eligibleAccount($email)->first(['email', 'role']);
        if ($user) {
            Password::broker()->sendResetLink([
                'email' => $user->email,
                'role' => $user->getRawOriginal('role'),
                'active' => true,
            ]);
        }
    }

    /** @return array{status: string, user: User|null} */
    public function reset(string $email, #[\SensitiveParameter] string $token, #[\SensitiveParameter] string $password): array
    {
        return DB::transaction(function () use ($email, $token, $password): array {
            $user = $this->eligibleAccount($email)
                ->lockForUpdate()
                ->first();

            if (! $user) {
                return ['status' => Password::INVALID_TOKEN, 'user' => null];
            }

            // Keep Laravel's token validation and consumption inside the same
            // account lock as the password write and bearer revocation.
            $status = Password::broker()->reset([
                'email' => $user->email,
                'role' => $user->getRawOriginal('role'),
                'active' => true,
                'token' => $token,
                'password' => $password,
            ], function () use ($user, $password): void {
                $this->replaceHashWithinTransaction($user, Hash::make($password));
            });

            return ['status' => $status, 'user' => $status === Password::PASSWORD_RESET ? $user : null];
        }, 3);
    }

    /** The caller owns the transaction and the staff account lock. */
    public function replaceHashWithinTransaction(User $user, #[\SensitiveParameter] string $passwordHash): void
    {
        $notificationEmail = (string) ($user->getRawOriginal('email') ?: $user->email);
        $user->password = $passwordHash;
        $user->setRememberToken(Str::random(60));
        $user->save();
        $user->purgeApiTokens();
        $this->signals->record(
            InternalSignal::ADMIN_PASSWORD_RESET,
            (string) Str::uuid(),
            ['email' => $notificationEmail],
            'user',
            $user->id,
        );
    }
}
