<?php

declare(strict_types=1);

namespace App\Services;

use App\Auth\AdminPermissionMatrix;
use App\Models\User;
use App\Support\ModeratorEditorVersion;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/** Content-staff identity writes; session MFA and role authorization stay with their owners. */
final class AdminModeratorAuthoringService
{
    public function __construct(private readonly AdminPasswordService $passwords) {}

    /** @param array<string,mixed> $validated @param Closure(User):void $complete */
    public function create(array $validated, Closure $complete): User
    {
        return DB::transaction(function () use ($validated, $complete): User {
            $moderator = new User;
            $moderator->forceFill($this->profileFields($validated) + [
                'email' => strtolower(trim((string) $validated['email'])),
                'password' => Hash::make((string) $validated['password']),
                'role' => 'moderator', 'email_verified_at' => now(),
            ])->save();
            $complete($moderator);

            return $moderator;
        }, 3);
    }

    /** @param array<string,mixed> $validated */
    public function update(User $actor, int $id, #[\SensitiveParameter] array $validated, string $editorVersion): void
    {
        DB::transaction(function () use ($actor, $id, $validated, $editorVersion): void {
            $moderator = User::query()->whereKey($id)->where('role', 'moderator')->lockForUpdate()->firstOrFail();
            $permissions = app(AdminPermissionMatrix::class);
            abort_unless($permissions->canManageContentStaff($actor, $moderator), 403);
            if (! $permissions->allowsCapability($actor, AdminPermissionMatrix::ACCOUNT_CREDENTIALS)) {
                unset($validated['manage_credentials'], $validated['phone']);
            }
            if (! hash_equals(ModeratorEditorVersion::for($moderator), $editorVersion)) {
                throw ValidationException::withMessages([
                    'editor_version' => ["تغيّرت بيانات مسؤول المحتوى منذ فتح الصفحة\nأعد تحميلها قبل الحفظ"],
                ]);
            }
            $updates = $this->profileFields($validated + $moderator->only(['active', 'name_en'])) + [
                'profile_revision' => (int) $moderator->profile_revision + 1,
            ];
            // A profile edit must not change credentials just because a
            // password manager submitted a filled email/password input.
            $passwordHash = null;
            if ((bool) ($validated['manage_credentials'] ?? false)) {
                if (array_key_exists('email', $validated)) {
                    $email = strtolower(trim((string) $validated['email']));
                    $updates['email'] = $email;
                    if (! hash_equals(strtolower(trim((string) $moderator->email)), $email)) {
                        $updates['email_verified_at'] = null;
                    }
                }
                if (filled($validated['password'] ?? null)) {
                    $passwordHash = Hash::make((string) $validated['password']);
                }
            }
            $moderator->forceFill($updates);
            if ($passwordHash !== null) {
                $this->passwords->replaceHashWithinTransaction($moderator, $passwordHash);
            } else {
                $moderator->save();
            }
        }, 3);
    }

    private function profileFields(array $validated): array
    {
        return (array_key_exists('phone', $validated) ? [
            'phone' => filled($validated['phone']) ? trim((string) $validated['phone']) : null,
        ] : []) + [
            'name_ar' => trim((string) $validated['name_ar']),
            'name_en' => filled($validated['name_en'] ?? null) ? trim((string) $validated['name_en']) : null,
            'active' => (bool) ($validated['active'] ?? false),
        ];
    }
}
