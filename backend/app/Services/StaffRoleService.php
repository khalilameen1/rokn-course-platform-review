<?php

declare(strict_types=1);

namespace App\Services;

use App\Auth\AdminPermissionMatrix;
use App\Auth\StaffAccess;
use App\Models\StaffMember;
use App\Models\StaffRole;
use App\Models\User;
use App\Support\AdminAuditChangeRecorder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;

final class StaffRoleService
{
    public function seedDefaults(): void
    {
        DB::transaction(function (): void {
            foreach (array_keys(StaffAccess::permissionLabels()) as $permission) {
                Permission::findOrCreate($permission, 'web');
            }
            foreach ([
                'owner' => array_keys(StaffAccess::permissionLabels()),
                'finance' => ['finance.read', 'finance.manage'],
                'customer_support' => ['support.read'],
                'content_editor' => ['content.read', 'content.manage', 'projects.read', 'projects.manage'],
            ] as $name => $permissions) {
                $role = StaffRole::findOrCreate($name, 'web');
                if ($role->wasRecentlyCreated || $name === 'owner') {
                    $role->givePermissionTo($permissions);
                }
            }
        }, 3);
    }

    /** @param list<int> $roleIds */
    public function assign(User $actor, int $userId, array $roleIds, ?array $originalRoles = null): StaffMember
    {
        abort_unless(app(AdminPermissionMatrix::class)->isAdministrator($actor), 403);

        return DB::transaction(function () use ($actor, $userId, $roleIds, $originalRoles): StaffMember {
            $user = User::query()->lockForUpdate()->findOrFail($userId);
            $roles = StaffRole::query()->where('guard_name', 'web')->whereIn('id', $roleIds)->orderBy('id')->lockForUpdate()->with('permissions')->get();
            if (! in_array($user->role, ['admin', 'moderator'], true) || ! $user->active
                || count($roleIds) === 0 || $roles->count() !== count(array_unique($roleIds))) {
                throw ValidationException::withMessages(['role_ids' => 'اختر حساب فريق نشطًا وأدوارًا صالحة']);
            }
            $member = StaffMember::query()->firstOrNew(['user_id' => $user->id]);
            $permissions = $roles->flatMap(fn (StaffRole $role) => $role->permissions->pluck('name'));
            if ($actor->is($user) && array_diff(
                array_keys(StaffAccess::permissionLabels()),
                $permissions->merge($member->exists ? $member->getDirectPermissions()->pluck('name') : [])->all(),
            ) !== []) {
                throw ValidationException::withMessages(['role_ids' => 'لا يمكنك تقليل صلاحيات حسابك من جلسته الحالية']);
            }
            $currentRoles = $member->exists ? $member->roles()->get()->sortBy('id') : collect();
            $current = $currentRoles->pluck('id')->map(fn ($id): int => (int) $id)->all();
            if ($originalRoles !== null) {
                $original = collect($originalRoles)->map(fn ($id): int => (int) $id)->sort()->values();
                if ($original->all() !== $current) {
                    throw ValidationException::withMessages(['role_ids' => 'تغيّرت الصلاحيات منذ فتح النموذج أعد فتحه ثم احفظ تعديلك']);
                }
            }
            if (! $member->exists) {
                $member->save();
            }
            $member->syncRoles($roles);
            AdminAuditChangeRecorder::recordStaffRoles($member, $currentRoles->pluck('name', 'id')->all(), $roles->pluck('name', 'id')->all());
            request()->attributes->remove('staff-permissions:'.$userId);

            return $member;
        }, 3);
    }

    /** @return array<int,string> */
    public function eligibleAccounts(): array
    {
        return User::query()->whereIn('role', ['admin', 'moderator'])->where('active', true)
            ->orderBy('email')->pluck('email', 'id')->all();
    }

    /** @return array<int,string> */
    public function roles(): array
    {
        return StaffRole::query()->where('guard_name', 'web')->orderBy('name')->pluck('name', 'id')->all();
    }
}
