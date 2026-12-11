<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\AdminAuditChangeRecorder;
use App\Traits\RecordsStaffChanges;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Spatie\Permission\Models\Role;

final class StaffRole extends Role
{
    use RecordsStaffChanges;

    public function syncPermissions(...$permissions): static
    {
        if (! $this->exists) {
            return parent::syncPermissions(...$permissions);
        }

        return $this->getConnection()->transaction(function () use ($permissions): static {
            $this->newQuery()->whereKey($this->getKey())->lockForUpdate()->firstOrFail();
            $before = $this->permissions()->get()->pluck('name')->sort()->values()->all();
            parent::syncPermissions(...$permissions);
            $after = $this->permissions()->get()->pluck('name')->sort()->values()->all();
            AdminAuditChangeRecorder::recordRolePermissions($this, $before, $after);

            return $this;
        }, 3);
    }

    /** Staff roles attach only to staff subjects, never to the learner User model. */
    public function users(): BelongsToMany
    {
        return $this->morphedByMany(StaffMember::class, 'model', config('permission.table_names.model_has_roles'), 'role_id', 'model_id');
    }
}
