<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Auth\AdminPermissionMatrix;
use App\Filament\Resources\ModeratorResource;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;

final class ModeratorController extends Controller
{
    public function index(): RedirectResponse
    {
        return redirect(ModeratorResource::getUrl());
    }

    public function create(): RedirectResponse
    {
        return redirect(ModeratorResource::getUrl('create'));
    }

    public function edit(User $moderator): RedirectResponse
    {
        $this->assertModerator($moderator);
        abort_unless(app(AdminPermissionMatrix::class)->canManageContentStaff(auth('web')->user(), $moderator), 403);

        return redirect(ModeratorResource::getUrl('edit', ['record' => $moderator->id]));
    }

    private function assertModerator(User $user): void
    {
        abort_unless(strtolower((string) $user->role) === 'moderator', 404);
    }
}
