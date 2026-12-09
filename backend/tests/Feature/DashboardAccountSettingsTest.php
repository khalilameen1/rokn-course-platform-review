<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Auth\AdminSessionIdentity;
use App\Filament\Auth\EditStaffProfile;
use App\Http\Middleware\RequireAdminMfa;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

final class DashboardAccountSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_moderator_can_update_own_login_without_losing_the_current_session(): void
    {
        $moderator = new User;
        $moderator->forceFill([
            'name_ar' => 'محرر المحتوى',
            'email' => 'moderator@example.test',
            'password' => Hash::make('old-password-123'),
            'role' => 'moderator',
            'active' => true,
        ])->save();
        $this->withoutMiddleware(RequireAdminMfa::class);

        Notification::fake();
        $response = $this->actingAs($moderator)->post(route('admin.update_admin_data'), [
            'email' => 'moderator.updated@example.test',
            'password' => 'new-password-123',
            'current_password' => 'old-password-123',
        ]);

        $response
            ->assertRedirect(EditStaffProfile::getUrl())
            ->assertSessionHas(
                AdminSessionIdentity::SESSION_KEY,
                app(AdminSessionIdentity::class)->fingerprint($moderator->fresh())
            );

        $this->get(EditStaffProfile::getUrl(), ['Sec-Fetch-Dest' => 'document'])->assertOk()->assertSee('تم إرسال رابط تأكيد البريد الجديد');
        $this->assertAuthenticatedAs($moderator);
        $this->assertDatabaseHas('internal_signals', ['type' => 'admin.password_reset', 'aggregate_id' => $moderator->id]);
        self::assertSame('moderator@example.test', $moderator->fresh()->email);
        self::assertTrue(Hash::check('new-password-123', $moderator->fresh()->password));
    }

    public function test_current_password_spaces_survive_and_new_password_uses_a_byte_limit(): void
    {
        $this->withoutMiddleware(RequireAdminMfa::class);
        $old = ' deliberate spaces ';
        $staff = User::query()->forceCreate(['role' => 'moderator', 'active' => true,
            'email' => 'staff@example.test', 'password' => Hash::make($old)]);
        $request = ['email' => $staff->email, 'current_password' => $old];
        $this->actingAs($staff)->post(route('admin.update_admin_data'), $request + ['password' => str_repeat('م', 37)])
            ->assertSessionHasErrors('password')->assertSessionDoesntHaveErrors('current_password');
        self::assertTrue(Hash::check($old, $staff->fresh()->password));
        $this->post(route('admin.update_admin_data'), $request + ['password' => str_repeat('م', 36)])
            ->assertSessionHasNoErrors();
        self::assertTrue(Hash::check(str_repeat('م', 36), $staff->fresh()->password));
    }

    public function test_credentials_do_not_change_without_the_correct_current_password(): void
    {
        $moderator = new User;
        $moderator->forceFill([
            'name_ar' => 'محرر المحتوى',
            'email' => 'moderator@example.test',
            'password' => Hash::make('old-password-123'),
            'role' => 'moderator',
            'active' => true,
        ])->save();
        $this->withoutMiddleware(RequireAdminMfa::class);

        foreach ([[], ['current_password' => 'wrong-password-1']] as $proof) {
            $this->actingAs($moderator)->post(route('admin.update_admin_data'), [
                'email' => 'attacker@example.test',
                'password' => 'attacker-password-1',
            ] + $proof)->assertSessionHasErrors('current_password')
                ->assertSessionMissing('_old_input.current_password');
        }

        $fresh = $moderator->fresh();
        self::assertSame('moderator@example.test', $fresh->email);
        self::assertTrue(Hash::check('old-password-123', $fresh->password));
    }
}
