<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Settings\SiteSettings;
use App\Filament\Pages\AppSettings;
use App\Filament\Pages\ArtworkSettings;
use App\Http\Middleware\RequireAdminMfa;
use App\Models\DesignSetting;
use App\Settings\SocialProfileSettings;
use App\Models\Setting;
use App\Models\User;
use App\Services\AdminBunnyConnectionService;
use App\Services\PackageChannelPricingService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

final class FilamentAppSettingsWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_artwork_and_social_edits_do_not_conflict_in_either_save_order(): void
    {
        $appEditor = Livewire::test(AppSettings::class);
        $artworkEditor = Livewire::test(ArtworkSettings::class);
        $artworkEditor->fillForm(['slogan_1_ar' => 'هوية أحدث'])->call('save')
            ->assertHasNoFormErrors()->assertNotified('تم الحفظ');
        $appEditor->fillForm(['youtube_url' => 'https://www.youtube.com/@rokn'])->call('save')
            ->assertHasNoFormErrors()->assertNotified('تم الحفظ');
        $artworkEditor->fillForm(['slogan_1_ar' => 'هوية نهائية'])->call('save')->assertHasNoFormErrors();
        $design = DesignSetting::query()->sole();
        self::assertSame('هوية نهائية', $design->slogan_1_ar);
        self::assertSame('https://www.youtube.com/@rokn', (new SocialProfileSettings)->youtube_url);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(RequireAdminMfa::class);
        Http::preventStrayRequests();
        $this->actingAs(User::query()->forceCreate(['name_ar' => 'المدير', 'role' => 'admin', 'active' => true]), 'web');
        Filament::setCurrentPanel(Filament::getPanel('operations'));
    }

    public function test_read_does_not_create_singletons_or_expose_saved_secrets_and_old_editor_redirects(): void
    {
        Livewire::test(AppSettings::class)->assertFormFieldExists('youtube_url')->assertSet('data.bunny_api_key', null);
        self::assertSame(0, Setting::query()->count());
        self::assertSame(0, DesignSetting::query()->count());
        $setting = Setting::query()->create(['bunny_api_key_secret' => 'private-test-key']);
        $page = Livewire::test(AppSettings::class)->assertSet('data.bunny_api_key', null)->assertDontSee('private-test-key');
        self::assertStringNotContainsString('private-test-key', json_encode($page->get('data')));
        self::assertSame('private-test-key', $setting->fresh()->bunny_api_key_secret);
        $this->get(route('admin.settings'))->assertRedirect(AppSettings::getUrl());
    }

    public function test_editor_discount_matches_checkout_before_setup_and_preserves_an_explicit_zero(): void
    {
        $pricing = app(PackageChannelPricingService::class);
        self::assertSame(10.0, $pricing->directDiscountPercent());
        $page = Livewire::test(AppSettings::class);
        self::assertSame($pricing->directDiscountPercent(), (float) $page->get('data.direct_checkout_discount_percent'));
        $page->fillForm(['direct_checkout_discount_percent' => 0])->call('save')->assertHasNoFormErrors();
        self::assertSame(0.0, $pricing->directDiscountPercent());
    }

    public function test_save_normalizes_links_preserves_blank_keys_and_rotates_version_for_a_second_save(): void
    {
        $setting = Setting::query()->create(['bunny_api_key_secret' => 'original-key']);
        $page = Livewire::test(AppSettings::class);
        $version = $page->get('editorVersion');
        $page->fillForm(['site_name_ar' => 'رُكن', 'youtube_url' => 'https://www.youtube.com/@rokn', 'support_whatsapp_url' => '+201001234567',
            'bunny_api_key' => '', 'bunny_storage_password' => 'replacement-key'])->call('save')->assertHasNoFormErrors()->assertNotified('تم الحفظ');
        self::assertNotSame($version, $page->get('editorVersion'));
        self::assertSame('original-key', $setting->fresh()->bunny_api_key_secret);
        self::assertSame('replacement-key', $setting->fresh()->bunny_storage_password_secret);
        $page->assertSet('data.bunny_storage_password', null)->fillForm(['phone' => '+201234567890'])->call('save')->assertHasNoFormErrors();
        self::assertSame('+201234567890', (new SiteSettings)->phone);
        self::assertSame('https://wa.me/201001234567', (new SiteSettings)->support_whatsapp_url);
        self::assertStringContainsString('youtube.com/@rokn', (new SocialProfileSettings)->youtube_url);
        Http::assertNothingSent();
    }

    public function test_stale_settings_and_domain_link_errors_are_visible_without_partial_save(): void
    {
        $page = Livewire::test(AppSettings::class)->fillForm(['youtube_url' => 'https://example.test/not-youtube']);
        $page->call('save')->assertHasFormErrors(['youtube_url']);
        self::assertSame(0, Setting::query()->count());
        $page->fillForm(['youtube_url' => null]);
        (new SiteSettings)->fill(['site_name_ar' => 'نسخة أحدث'])->save();
        $page->call('save')->assertNotified('تغيّرت إعدادات التطبيق');
        self::assertSame('نسخة أحدث', (new SiteSettings)->site_name_ar);
    }

    public function test_initial_ai_settings_match_new_course_offers_and_keep_saved_overrides(): void
    {
        config(['course_plans.ai_tiers.guided.chat_message_limit' => 37,
            'course_plans.ai_tiers.mentor.chat_message_limit' => 83,
            'course_plans.ai_tiers.mentor.project_followup_message_limit' => 19]);
        $page = Livewire::test(AppSettings::class);
        $page->assertSet('data.ai_plan_policy.basic.chat_enabled', false)
            ->assertSet('data.ai_plan_policy.basic.project_feedback_level', 'pass_only')
            ->assertSet('data.ai_plan_policy.guided.chat_message_limit', 37)
            ->assertSet('data.ai_plan_policy.mentor.chat_message_limit', 83)
            ->assertSet('data.ai_plan_policy.mentor.project_followup_message_limit', 19);
        $offers = collect(app(\App\Services\CoursePlanDefinitionService::class)->defaults(0))->keyBy('code');
        foreach ($page->get('data.ai_plan_policy') as $code => $fields) {
            foreach ($fields as $field => $value) {
                self::assertSame($offers[$code][$field], $value);
            }
        }
        self::assertSame(0, Setting::query()->count());

        $page->fillForm(['ai_plan_policy.guided.chat_message_limit' => 12])->call('save')->assertHasNoFormErrors();
        Livewire::test(AppSettings::class)->assertSet('data.ai_plan_policy.guided.chat_message_limit', 12);
    }

    public function test_tier_ceilings_and_semantic_chat_rules_are_not_bypassed_by_the_native_form(): void
    {
        $page = Livewire::test(AppSettings::class)->fillForm(['ai_plan_policy.guided.chat_message_limit' => 999]);
        $page->call('save')->assertHasFormErrors(['ai_plan_policy.guided.chat_message_limit' => 'max']);
        $page->fillForm(['ai_plan_policy.guided.chat_message_limit' => 0, 'ai_plan_policy.guided.chat_enabled' => true]);
        $page->call('save')->assertHasFormErrors(['ai_plan_policy.guided.chat_message_limit']);
        self::assertSame(0, Setting::query()->count());
    }

    public function test_explicit_connection_test_uses_saved_key_without_returning_it_or_changing_settings(): void
    {
        config(['bunny.stream_api_key' => null, 'bunny.library_id' => null, 'bunny.library_audit_key' => null]);
        $setting = Setting::query()->create(['bunny_api_key_secret' => 'private-test-key', 'bunny_library_id' => '123']);
        $before = $setting->fresh()->getRawOriginal();
        Http::fake(['https://video.bunnycdn.com/library/123/videos?*' => Http::response(['items' => []])]);
        Livewire::test(AppSettings::class)->callAction('testBunny', [])->assertHasNoActionErrors()->assertNotified('تم الاتصال بنجاح')
            ->assertSet('data.bunny_api_key', null)->assertDontSee('private-test-key');
        Http::assertSent(fn ($request): bool => $request->hasHeader('AccessKey', 'private-test-key'));
        Http::assertSentCount(1);
        self::assertSame($before, $setting->fresh()->getRawOriginal());
    }

    public function test_bunny_audit_does_not_report_protected_delivery_when_originals_are_enabled(): void
    {
        config([
            'bunny.library_id' => '123',
            'bunny.stream_api_key' => 'stream-test-key',
            'bunny.library_audit_key' => 'core-read-test-key',
            'bunny.cdn_hostname' => 'rokn-video.example.test',
            'bunny.token_auth_key' => 'cdn-test-key',
        ]);
        Http::fake([
            'https://video.bunnycdn.com/library/123/videos?*' => Http::response(['items' => []]),
            'https://api.bunny.net/videolibrary/123' => Http::response([
                'Id' => 123, 'PullZoneId' => 456,
                'ExposeOriginals' => true, 'AllowEarlyPlay' => false, 'EnableMP4Fallback' => true,
                'PlayerTokenAuthenticationEnabled' => true, 'ApiKey' => 'must-not-be-returned',
            ]),
            'https://api.bunny.net/pullzone/456' => Http::response([
                'Id' => 456, 'Hostnames' => [['Value' => 'rokn-video.example.test']],
                'ZoneSecurityEnabled' => true, 'ZoneSecurityKey' => 'cdn-test-key',
            ]),
        ]);

        $result = app(AdminBunnyConnectionService::class)->test([]);

        self::assertTrue($result['success']);
        self::assertFalse($result['delivery_settings_verified']);
        self::assertSame(['إتاحة ملفات الفيديو الأصلية مفعّلة', 'إتاحة نسخ MP4 من الدروس مفعّلة'], $result['delivery_warnings']);
        self::assertStringNotContainsString('must-not-be-returned', json_encode($result));
        self::assertStringNotContainsString('cdn-test-key', json_encode($result));
        Http::assertSentInOrder([
            static fn ($request): bool => $request->method() === 'GET' && $request->hasHeader('AccessKey', 'stream-test-key'),
            static fn ($request): bool => $request->method() === 'GET' && $request->hasHeader('AccessKey', 'core-read-test-key'),
            static fn ($request): bool => $request->method() === 'GET' && $request->hasHeader('AccessKey', 'core-read-test-key'),
        ]);
    }

    public function test_moderator_is_denied_both_settings_and_connection_test(): void
    {
        $this->actingAs(User::query()->forceCreate(['name_ar' => 'المحرر', 'role' => 'moderator', 'active' => true]), 'web');
        $this->get(AppSettings::getUrl())->assertForbidden();
        self::assertFalse(AppSettings::canAccess());
    }
}
