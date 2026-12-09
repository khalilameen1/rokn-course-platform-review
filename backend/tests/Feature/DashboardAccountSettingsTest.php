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
use Filament\Facades\Filament;
use Livewire\Livewire;

final class DashboardAccountSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('operations'));
    }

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
        $this->actingAs($moderator, 'web');
        Livewire::test(EditStaffProfile::class)->fillForm([
            'email' => 'moderator.updated@example.test', 'password' => 'new-password-123',
            'passwordConfirmation' => 'new-password-123', 'current_password' => 'old-password-123',
        ])->call('save')->assertHasNoFormErrors()->assertNotified('تم إرسال طلب لتغيير البريد الإلكتروني');
        Notification::assertSentOnDemand(\Filament\Auth\Notifications\VerifyEmailChange::class,
            fn ($notification, $channels, $recipient): bool => $recipient->routes['mail'] === 'moderator.updated@example.test');
        self::assertSame(app(AdminSessionIdentity::class)->fingerprint($moderator->fresh()), session(AdminSessionIdentity::SESSION_KEY));
        $this->get(EditStaffProfile::getUrl(), ['Sec-Fetch-Dest' => 'document'])->assertOk();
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
        $this->actingAs($staff, 'web');
        $page = Livewire::test(EditStaffProfile::class)->fillForm($request + [
            'password' => str_repeat('م', 37), 'passwordConfirmation' => str_repeat('م', 37),
        ])->call('save')->assertHasFormErrors(['password'])->assertHasNoFormErrors(['current_password']);
        self::assertTrue(Hash::check($old, $staff->fresh()->password));
        $page->fillForm(['password' => str_repeat('م', 36), 'passwordConfirmation' => str_repeat('م', 36)])
            ->call('save')->assertHasNoFormErrors();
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

        $this->actingAs($moderator, 'web');
        foreach ([null, 'wrong-password-1'] as $proof) {
            Livewire::test(EditStaffProfile::class)->fillForm([
                'email' => 'attacker@example.test', 'password' => 'attacker-password-1',
                'passwordConfirmation' => 'attacker-password-1', 'current_password' => $proof,
            ])->call('save')->assertHasFormErrors(['current_password']);
            self::assertNull(session('_old_input.current_password'));
        }

        $fresh = $moderator->fresh();
        self::assertSame('moderator@example.test', $fresh->email);
        self::assertTrue(Hash::check('old-password-123', $fresh->password));
    }
}
