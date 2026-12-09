<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Services\StudentAccountStateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class UserDeactivationSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_deactivation_atomically_revokes_all_mobile_credentials(): void
    {
        $user = User::query()->forceCreate([
            'name' => 'Student',
            'email' => 'student@rokn.test',
            'role' => 'client',
            'active' => true,
            'api_token' => 'retired-legacy-token',
        ]);
        $user->generateApiToken();
        $user->generateApiToken();
        self::assertSame(2, $user->apiTokens()->count());
        $user->refresh();

        $admin = User::query()->forceCreate(['email' => 'admin-deactivation@rokn.test', 'role' => 'admin', 'active' => true]);
        $this->actingAs($admin, 'web');
        $accounts = app(StudentAccountStateService::class);
        $accounts->setActive($user, true, $accounts->editorVersion($user), false);

        $user->refresh();
        self::assertFalse((bool) $user->active);
        self::assertNull($user->getRawOriginal('api_token'));
        self::assertSame(0, $user->apiTokens()->count());
    }
}
