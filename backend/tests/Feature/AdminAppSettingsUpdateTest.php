<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Settings\SiteSettings;
use App\Filament\Pages\AppSettings;
use Filament\Facades\Filament;
use Livewire\Livewire;
use App\Http\Controllers\Admin\SettingsController;
use App\Http\Middleware\RequireAdminMfa;
use App\Settings\SocialProfileSettings;
use App\Models\Setting;
use App\Models\User;
use App\Services\AdminAppSettingsAuthoringService;
use App\Services\DeviceLoginService;
use App\Services\PublicAppSettingsService;
use App\Support\AppSettingsEditorVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class AdminAppSettingsUpdateTest extends TestCase
{
    use RefreshDatabase;

    public function test_settings_limits_storage_zone_and_preserves_the_saved_device_policy(): void
    {
        $this->signIn();
        $settings = Setting::query()->create(['device_login_policy' => 'single_device']);
        $page = Livewire::test(AppSettings::class)->fillForm([
            'device_login_policy' => null, 'bunny_storage_zone_name' => str_repeat('x', 256),
        ])->call('save')->assertHasFormErrors(['device_login_policy', 'bunny_storage_zone_name']);
        self::assertSame('single_device', $settings->fresh()->device_login_policy);
        Livewire::test(AppSettings::class)->fillForm(['bunny_storage_zone_name' => str_repeat('x', 255)])
            ->call('save')->assertHasNoFormErrors();
        self::assertSame('single_device', $settings->fresh()->device_login_policy);
        self::assertSame(255, strlen($settings->fresh()->bunny_storage_zone_name));
    }

    public function test_writer_normalizes_public_links_and_preserves_empty_submitted_secrets(): void
    {
        $this->forbidController();
        $settings = Setting::query()->firstOrCreate([]);
        $socialUrl = str_pad('https://www.youtube.com/@rokn?ref=', 2048, 'a');
        $settings->forceFill(['bunny_api_key_secret' => 'existing-test-key'])->save();
        app(AdminAppSettingsAuthoringService::class)->update([
            'editor_version' => $this->version(),
            'site_name_ar' => 'رُكن',
            'support_whatsapp_url' => '+٢٠١٠٠١٢٣٤٥٦٧',
            'youtube_url' => $socialUrl,
            'bunny_api_key' => '',
            'bunny_storage_password' => 'new-test-storage-key',
        ]);
        $settings->refresh();
        self::assertSame('رُكن', (new SiteSettings)->site_name_ar);
        self::assertSame('https://wa.me/201001234567', (new SiteSettings)->support_whatsapp_url);
        self::assertSame('existing-test-key', $settings->bunny_api_key_secret);
        self::assertSame('new-test-storage-key', $settings->bunny_storage_password_secret);
        self::assertNotSame('new-test-storage-key', $settings->getRawOriginal('bunny_storage_password_secret'));
        self::assertSame($socialUrl, (new SocialProfileSettings)->youtube_url);
        self::assertSame($socialUrl, app(PublicAppSettingsService::class)->snapshot()['social_media']['youtube']);
        Http::assertNothingSent();
    }

    public function test_contact_number_is_validated_before_saving_and_read_in_international_format(): void
    {
        $writer = app(AdminAppSettingsAuthoringService::class);
        $public = app(PublicAppSettingsService::class);
        foreach (['00201000694567', '٠١٠٠٠٦٩٤٥٦٧'] as $phone) {
            $writer->update(['editor_version' => $this->version(), 'phone' => $phone]);
            self::assertSame('+201000694567', (new SiteSettings)->phone);
            self::assertSame('+201000694567', $public->snapshot()['support_contacts']['phone']);
        }
        try {
            $writer->update(['editor_version' => $this->version(), 'phone' => '1------']);
            self::fail('Invalid contact number was accepted');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('phone', $exception->errors());
        }
        self::assertSame('+201000694567', (new SiteSettings)->phone);
        $writer->update(['editor_version' => $this->version(), 'phone' => '']);
        self::assertNull($public->snapshot()['support_contacts']['phone']);
    }

    public function test_invalid_international_support_number_is_refused(): void
    {
        $this->expectException(ValidationException::class);
        app(AdminAppSettingsAuthoringService::class)->update([
            'editor_version' => $this->version(),
            'support_whatsapp_url' => 'https://wa.me/20123456',
        ]);
    }

    public function test_stale_editor_cannot_overwrite_new_settings_or_design_fields(): void
    {
        $this->forbidController();
        $stale = $this->version();
        $writer = app(AdminAppSettingsAuthoringService::class);
        $writer->update(['editor_version' => $stale, 'site_name_ar' => 'اسم حديث', 'youtube_url' => 'https://www.youtube.com/@rokn']);
        try {
            $writer->update(['editor_version' => $stale, 'site_name_ar' => 'اسم قديم', 'youtube_url' => null]);
            self::fail('Stale settings must not overwrite either singleton.');
        } catch (ValidationException $error) {
            self::assertArrayHasKey('editor_version', $error->errors());
        }
        self::assertSame('اسم حديث', (new SiteSettings)->site_name_ar);
        self::assertNotNull((new SocialProfileSettings)->youtube_url);
    }

    public function test_outer_rollback_restores_settings_design_and_device_locks_together(): void
    {
        $this->forbidController();
        $settings = Setting::query()->firstOrCreate([]);
        $settings->forceFill(['device_login_policy' => 'single_device'])->save();
        $user = User::query()->forceCreate([
            'name' => 'Student', 'email' => 'settings-device@rokn.test', 'role' => 'client',
            'active' => true, 'password' => 'test-only', 'locked_device_id' => 'device-one',
        ]);
        $version = $this->version();
        $beforeProfiles = (new SocialProfileSettings)->toArray();
        try {
            DB::transaction(function () use ($user, $version): void {
                app(AdminAppSettingsAuthoringService::class)->update([
                    'editor_version' => $version,
                    'device_login_policy' => DeviceLoginService::POLICY_MULTIPLE,
                    'youtube_url' => 'https://www.youtube.com/@rokn',
                ]);
                self::assertNull($user->fresh()->locked_device_id);
                throw new \RuntimeException('outer operation failed');
            });
            self::fail('The enclosing operation must roll back.');
        } catch (\RuntimeException $error) {
            self::assertSame('outer operation failed', $error->getMessage());
        }
        self::assertSame('device-one', $user->fresh()->locked_device_id);
        self::assertSame('single_device', $settings->fresh()->device_login_policy);
        self::assertSame($beforeProfiles, (new SocialProfileSettings)->toArray());
        self::assertSame($version, $this->version());
    }

    public function test_incomplete_ai_policy_is_a_validation_error_without_partial_save(): void
    {
        $this->forbidController();
        $version = $this->version();
        try {
            app(AdminAppSettingsAuthoringService::class)->update([
                'editor_version' => $version, 'site_name_ar' => 'لا يحفظ', 'ai_plan_policy' => [],
            ]);
            self::fail('The policy must contain every subscription tier.');
        } catch (ValidationException $error) {
            self::assertArrayHasKey('ai_plan_policy', $error->errors());
        }
        self::assertSame($version, $this->version());
    }

    public function test_domain_validation_errors_do_not_flash_or_save_provider_keys(): void
    {
        $this->signIn();
        Livewire::test(AppSettings::class)->fillForm([
            'youtube_url' => 'https://example.test/not-a-youtube-account',
            'bunny_api_key' => 'test-key-must-not-flash',
            'bunny_storage_password' => 'test-password-must-not-flash',
            'bunny_security_key' => 'test-security-key-must-not-flash',
        ])->call('save')->assertHasFormErrors(['youtube_url'])
            ->assertSet('data.youtube_url', 'https://example.test/not-a-youtube-account');
        self::assertDatabaseCount('settings', 0);
        self::assertStringNotContainsString('must-not-flash', serialize(session()->all()));
    }

    public function test_native_validation_errors_do_not_flash_secrets_or_test_invalid_credentials(): void
    {
        $this->signIn();
        $secrets = ['bunny_api_key' => 'test-key-must-not-flash', 'bunny_storage_password' => 'test-password-must-not-flash',
            'bunny_security_key' => 'test-security-must-not-flash'];
        Livewire::test(AppSettings::class)->fillForm($secrets + ['direct_checkout_discount_percent' => -1])
            ->call('save')->assertHasFormErrors(['direct_checkout_discount_percent']);
        Livewire::test(AppSettings::class)->callAction('testBunny', ['api_key' => 'connection-must-not-flash', 'library_id' => 'invalid-library'])
            ->assertHasActionErrors(['library_id']);
        self::assertStringNotContainsString('must-not-flash', serialize(session()->all()));
        self::assertDatabaseCount('settings', 0);
        Http::assertNothingSent();
    }

    public function test_invalid_contact_email_never_flashes_submitted_bunny_secrets(): void
    {
        $this->signIn();
        Livewire::test(AppSettings::class)->fillForm([
            'email' => 'not-an-email', 'bunny_api_key' => 'must-not-enter-session',
            'bunny_storage_password' => 'must-not-enter-session-either',
        ])->call('save')->assertHasFormErrors(['email']);
        self::assertStringNotContainsString('must-not-enter-session', serialize(session()->all()));
        self::assertDatabaseCount('settings', 0);
    }

    private function signIn(): void
    {
        $this->withoutMiddleware(RequireAdminMfa::class);
        Http::preventStrayRequests();
        $this->actingAs(User::query()->forceCreate(['role' => 'admin', 'active' => true]), 'web');
        Filament::setCurrentPanel(Filament::getPanel('operations'));
    }

    private function version(): string
    {
        return AppSettingsEditorVersion::for(Setting::query()->first() ?? new Setting, (new SocialProfileSettings)->toArray() + (new SiteSettings)->toArray());
    }

    private function forbidController(): void
    {
        Http::preventStrayRequests();
        $this->app->bind(SettingsController::class, static function (): never {
            throw new \LogicException('Settings writer must not resolve the HTTP adapter.');
        });
    }
}
