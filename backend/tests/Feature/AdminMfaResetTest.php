<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Auth\TwoFactorAuthenticationProvider;
use App\Filament\Resources\ModeratorResource\Pages\EditModerator;
use App\Http\Middleware\RequireAdminMfa;
use App\Models\AdminAuditLog;
use App\Models\InternalSignal;
use App\Models\User;
use App\Services\AdminMfaResetService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

final class AdminMfaResetTest extends TestCase
{
    use RefreshDatabase;

    public function test_console_reset_clears_enrolment_and_writes_an_audit_entry(): void
    {
        $moderator = $this->enrolled('moderator', 'Mod@Rokn.test');
        $rememberToken = $moderator->remember_token;

        $this->artisan('admin:mfa-reset', ['email' => 'mod@rokn.test', '--force' => true])
            ->expectsOutputToContain('MFA reset for')
            ->assertExitCode(0);

        $fresh = $moderator->fresh();
        self::assertNull($fresh->two_factor_confirmed_at);
        self::assertNull($fresh->getRawOriginal('two_factor_secret'));
        self::assertNull($fresh->two_factor_recovery_codes);
        self::assertNull($fresh->two_factor_last_used_step);
        self::assertNotSame($rememberToken, $fresh->remember_token);
        $this->assertDatabaseHas('internal_signals', ['type' => 'admin.mfa_reset', 'aggregate_id' => $moderator->id]);
        app(AdminMfaResetService::class)->reset($fresh);
        self::assertSame(1, InternalSignal::where('type', 'admin.mfa_reset')->count());
        $audit = AdminAuditLog::query()->sole();
        self::assertNull($audit->causer_id);
        self::assertSame('console.admin.mfa-reset', $audit->event);
        self::assertSame((string) $moderator->id, $audit->getExtraProperty('route_parameters')['target_user_id']);
    }

    public function test_console_reset_requires_confirmation_and_a_staff_account(): void
    {
        $admin = $this->enrolled('admin', 'owner@rokn.test');
        $this->enrolled('client', 'learner@rokn.test');

        $this->artisan('admin:mfa-reset', ['email' => 'owner@rokn.test'])
            ->expectsConfirmation('Reset MFA for owner@rokn.test (admin)? They must enrol a new authenticator at next login.', 'no')
            ->assertExitCode(1);
        self::assertNotNull($admin->fresh()->two_factor_confirmed_at);

        $this->artisan('admin:mfa-reset', ['email' => 'learner@rokn.test', '--force' => true])->assertExitCode(1);
        $this->artisan('admin:mfa-reset', ['email' => 'missing@rokn.test', '--force' => true])->assertExitCode(1);
        self::assertSame(0, AdminAuditLog::query()->count());
    }

    public function test_admin_resets_a_moderator_only_after_typing_their_email(): void
    {
        $this->withoutMiddleware(RequireAdminMfa::class);
        $admin = $this->enrolled('admin', 'owner@rokn.test');
        $moderator = $this->enrolled('moderator', 'mod@rokn.test');

        $this->actingAs($admin);
        Filament::setCurrentPanel(Filament::getPanel('operations'));
        Livewire::test(EditModerator::class, ['record' => $moderator->id])
            ->callAction('resetMfa', ['confirm_email' => 'someone@rokn.test'])
            ->assertHasActionErrors(['confirm_email']);
        self::assertNotNull($moderator->fresh()->two_factor_confirmed_at);

        Livewire::test(EditModerator::class, ['record' => $moderator->id])
            ->callAction('resetMfa', ['confirm_email' => ' MOD@rokn.test '])->assertHasNoActionErrors();
        self::assertNull($moderator->fresh()->two_factor_confirmed_at);
    }

    public function test_moderator_editor_cannot_reset_an_administrator_or_a_peer_without_permission(): void
    {
        $this->withoutMiddleware(RequireAdminMfa::class);
        $admin = $this->enrolled('admin', 'owner@rokn.test');
        $otherAdmin = $this->enrolled('admin', 'second@rokn.test');
        $moderator = $this->enrolled('moderator', 'mod@rokn.test');
        $peer = $this->enrolled('moderator', 'peer@rokn.test');
        Filament::setCurrentPanel(Filament::getPanel('operations'));
        $this->actingAs($admin);
        Livewire::test(EditModerator::class, ['record' => $otherAdmin->id])->assertNotFound();
        $this->flushSession();
        $this->actingAs($moderator);
        Livewire::test(EditModerator::class, ['record' => $peer->id])->assertForbidden();
        self::assertNotNull($otherAdmin->fresh()->two_factor_confirmed_at);
        self::assertNotNull($peer->fresh()->two_factor_confirmed_at);
    }

    public function test_reset_account_is_sent_to_enrolment_on_next_request(): void
    {
        $moderator = $this->enrolled('moderator', 'mod@rokn.test');
        $this->artisan('admin:mfa-reset', ['email' => 'mod@rokn.test', '--force' => true])->assertExitCode(0);

        $this->actingAs($moderator->fresh())
            ->get(route('admin.dashboard'))
            ->assertRedirect(route('admin.mfa.setup'));
    }

    private function enrolled(string $role, string $email): User
    {
        $user = User::query()->forceCreate([
            'name' => ucfirst($role), 'email' => $email, 'role' => $role, 'active' => true,
            'password' => bcrypt(Str::random(20)), 'remember_token' => Str::random(60),
        ]);
        $user->forceFill([
            'two_factor_secret' => Crypt::encrypt(app(TwoFactorAuthenticationProvider::class)->generateSecretKey()),
            'two_factor_confirmed_at' => now(),
            'two_factor_last_used_step' => 1,
            'two_factor_recovery_codes' => Crypt::encrypt(json_encode(['ABCD-EFGH-1234'])),
        ])->save();

        return $user;
    }
}
