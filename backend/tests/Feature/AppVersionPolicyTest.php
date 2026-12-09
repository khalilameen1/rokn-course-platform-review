<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AppVersion;
use App\Services\AppReleaseAuthoringService;
use App\Services\AppReleaseChannelService;
use App\Services\AppReleasePolicyService;
use App\Support\AppVersionEditorVersion;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AppVersionPolicyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware();

        Schema::create('admin_singleton_locks', function (Blueprint $table): void {
            $table->string('lock_key')->primary();
            $table->timestamps();
        });

        Schema::create('app_versions', function (Blueprint $table): void {
            $table->id();
            $table->string('platform');
            $table->string('distribution_channel')->nullable();
            $table->string('version_name');
            $table->integer('version_code')->nullable();
            $table->integer('build_number')->nullable();
            $table->boolean('is_force_update')->default(false);
            $table->boolean('is_active')->default(true);
            $table->text('update_message_ar')->nullable();
            $table->text('update_message_en')->nullable();
            $table->string('download_url')->nullable();
            $table->text('release_notes_ar')->nullable();
            $table->text('release_notes_en')->nullable();
            $table->timestamps();
        });
    }

    public function test_only_a_complete_store_path_for_rokn_can_be_published(): void
    {
        $policy = app(AppReleasePolicyService::class);
        self::assertTrue($policy->isAllowedDownloadUrl('appstore', 'https://apps.apple.com/eg/app/rokn/id6819903074'));
        self::assertFalse($policy->isAllowedDownloadUrl('appstore', 'https://apps.apple.com/other/eg/app/rokn/id6819903074'));
        self::assertFalse($policy->isAllowedDownloadUrl('appstore', 'https://apps.apple.com/eg/app/rokn/id123'));
    }

    public function test_download_routes_accept_only_the_intended_app_and_channel(): void
    {
        $policy = app(AppReleasePolicyService::class);
        foreach ([
            ['play', 'https://play.google.com/store/apps/details?id=com.rokn', true],
            ['appstore', 'https://apps.apple.com/eg/app/rokn/id6819903074', true],
            ['direct', 'https://rokn.app/downloads/Rokn.apk', true],
            ['direct', 'https://www.rokn.app/releases/Rokn.apk', true],
            ['play', 'https://rokn.app/Rokn.apk', false],
            ['play', 'https://play.google.com.evil.example/store/apps/com.rokn', false],
            ['appstore', 'https://itunes.apple.com/app/rokn', false],
            ['appstore', 'https://apps.apple.com/app/id123', false],
            ['direct', 'https://cdn.example/Rokn.apk', false],
            ['play', 'https://play.google.com/store/apps/details?id=another.app', false],
            ['play', 'https://play.google.com/about', false],
            ['appstore', 'https://apps.apple.com/eg/developer/rokn/id123', false],
            ['direct', 'https://rokn.app/downloads/latest', false],
            ['direct', 'https://rokn.com/releases/Rokn.apk', false],
            ['direct', 'http://rokn.app/Rokn.apk', false],
            ['direct', 'https://rokn.app/Rokn.apk#download', false],
            ['direct', 'https://user:pass@rokn.app/Rokn.apk', false],
        ] as [$channel, $url, $allowed]) {
            self::assertSame($allowed, $policy->isAllowedDownloadUrl($channel, $url), $channel.' '.$url);
        }
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('app_versions');
        Schema::dropIfExists('admin_singleton_locks');
        parent::tearDown();
    }

    public function test_no_active_version_is_a_valid_no_update_response(): void
    {
        $this->postJson('/api/v1/app/check-version', [
            'platform' => 'android',
            'version' => 10,
            'distribution_channel' => 'play',
        ])->assertOk()
            ->assertJsonPath('data.update_required', false)
            ->assertJsonPath('data.is_force_update', false)
            ->assertJsonPath('data.policy_configured', false)
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_unavailable_release_storage_does_not_clear_a_forced_update(): void
    {
        $this->insertVersion('android', '1.1.0', 11, null, true, 'play');
        $payload = ['platform' => 'android', 'version' => 10, 'distribution_channel' => 'play'];
        $this->postJson('/api/v1/app/check-version', $payload)->assertOk()->assertJsonPath('data.is_force_update', true);

        Schema::rename('app_versions', 'offline_versions');
        try {
            $this->postJson('/api/v1/app/check-version', $payload)->assertStatus(503)->assertJsonMissingPath('data.update_required');
        } finally {
            Schema::rename('offline_versions', 'app_versions');
        }

        $this->postJson('/api/v1/app/check-version', $payload)->assertOk()->assertJsonPath('data.is_force_update', true);
    }

    public function test_android_uses_numeric_version_code_and_detects_any_forced_hop(): void
    {
        $this->insertVersion('android', '1.1.0', 11, null, true, 'play');
        $this->insertVersion('android', '1.2.0', 12, null, false, 'play');

        $this->postJson('/api/v1/app/check-version', [
            'platform' => 'android',
            'version' => 10,
            'distribution_channel' => 'play',
        ])->assertOk()
            ->assertJsonPath('data.update_required', true)
            ->assertJsonPath('data.is_force_update', true)
            ->assertJsonPath('data.latest_version_code', 12)
            ->assertJsonPath('data.latest_version', '1.2.0');

        $this->postJson('/api/v1/app/check-version', [
            'platform' => 'android',
            'version' => 12,
            'distribution_channel' => 'play',
        ])->assertOk()->assertJsonPath('data.update_required', false);
    }

    public function test_ios_build_number_is_authoritative_even_when_marketing_versions_disagree(): void
    {
        $this->insertVersion('ios', '9.0.0', null, 39, false, 'appstore');
        $this->insertVersion('ios', '1.9.0', null, 40, false, 'appstore');

        $this->postJson('/api/v1/app/check-version', [
            'platform' => 'ios',
            'version' => '9.0.0',
            'build_number' => 39,
            'distribution_channel' => 'appstore',
        ])->assertOk()
            ->assertJsonPath('data.update_required', true)
            ->assertJsonPath('data.is_force_update', false)
            ->assertJsonPath('data.latest_build_number', 40)
            ->assertJsonPath('data.latest_version', '1.9.0');
    }

    public function test_ios_requires_a_build_number_and_an_explicit_channel(): void
    {
        $this->postJson('/api/v1/app/check-version', [
            'platform' => 'ios',
            'version' => '1.1.0',
        ])->assertUnprocessable()->assertJsonValidationErrors(['build_number', 'distribution_channel']);
    }

    public function test_ios_forced_hops_use_build_numbers_and_ignore_rows_without_them(): void
    {
        $this->insertVersion('ios', '9.0.0', null, 40, true, 'appstore');
        $this->insertVersion('ios', '1.0.0', null, 41, false, 'appstore');
        $this->insertVersion('ios', '99.0.0', null, null, true, 'appstore');
        $payload = ['platform' => 'ios', 'version' => '9.0.0', 'distribution_channel' => 'appstore'];

        $this->postJson('/api/v1/app/check-version', $payload + ['build_number' => 39])
            ->assertOk()->assertJsonPath('data.latest_build_number', 41)
            ->assertJsonPath('data.minimum_supported_build_number', 40)
            ->assertJsonPath('data.is_force_update', true);
        $this->postJson('/api/v1/app/check-version', $payload + ['build_number' => 40])
            ->assertOk()->assertJsonPath('data.update_required', true)
            ->assertJsonPath('data.is_force_update', false);
        $this->postJson('/api/v1/app/check-version', $payload + ['build_number' => 41])
            ->assertOk()->assertJsonPath('data.update_required', false);
    }

    public function test_invalid_platform_specific_versions_are_rejected(): void
    {
        $this->postJson('/api/v1/app/check-version', [
            'platform' => 'android',
            'version' => '1.2.3',
        ])->assertUnprocessable()->assertJsonValidationErrors('version');

        $this->postJson('/api/v1/app/check-version', [
            'platform' => 'ios',
            'version' => 'latest',
            'build_number' => 0,
        ])->assertUnprocessable()->assertJsonValidationErrors(['version', 'build_number']);
    }

    public function test_android_channels_never_leak_release_urls_into_each_other(): void
    {
        $this->insertVersion('android', '4.0.0', 40, null, false, 'play');
        $this->insertVersion('android', '5.0.0', 50, null, true, 'direct');

        $this->postJson('/api/v1/app/check-version', [
            'platform' => 'android',
            'version' => 39,
            'distribution_channel' => 'play',
        ])->assertOk()
            ->assertJsonPath('data.latest_version_code', 40)
            ->assertJsonPath('data.distribution_channel', 'play')
            ->assertJsonPath(
                'data.download_url',
                'https://play.google.com/store/apps/details?id=com.rokn',
            );

        $this->postJson('/api/v1/app/check-version', [
            'platform' => 'android',
            'version' => 39,
            'distribution_channel' => 'direct',
        ])->assertOk()
            ->assertJsonPath('data.latest_version_code', 50)
            ->assertJsonPath('data.distribution_channel', 'direct')
            ->assertJsonPath('data.download_url', 'https://rokn.app/downloads/Rokn.apk');
    }

    public function test_android_requires_an_explicit_channel_instead_of_guessing_a_store(): void
    {
        $this->insertVersion('android', '3.0.0', 30, null, false, 'play');
        $this->insertVersion('android', '4.0.0', 40, null, true, 'direct');
        $this->insertVersion('android', '2.5.0', 25, null, false, null);

        $this->postJson('/api/v1/app/check-version', [
            'platform' => 'android',
            'version' => 20,
        ])->assertUnprocessable()->assertJsonValidationErrors('distribution_channel');
    }

    public function test_contract_incompatibility_forces_only_an_actionable_newer_release(): void
    {
        config()->set('mobile_contract.minimum_supported_version', 2);
        config()->set('mobile_contract.required_capabilities', ['app_update_policy_v2']);
        $this->insertVersion('android', '3.1.0', 31, null, false, 'play');

        $this->postJson('/api/v1/app/check-version', [
            'platform' => 'android',
            'version' => 30,
            'distribution_channel' => 'play',
            'api_contract_version' => 1,
            'capabilities' => [],
        ])->assertOk()
            ->assertJsonPath('data.update_required', true)
            ->assertJsonPath('data.is_force_update', true)
            ->assertJsonPath('data.client_compatible', false)
            ->assertJsonPath('data.api_contract.canonical_base', '/api/v1')
            ->assertJsonMissingPath('data.api_contract.legacy_base')
            ->assertJsonPath('data.api_contract.client_version', 1)
            ->assertJsonPath('data.api_contract.missing_capabilities.0', 'app_update_policy_v2');

        $this->postJson('/api/v1/app/check-version', [
            'platform' => 'android',
            'version' => 31,
            'distribution_channel' => 'play',
            'api_contract_version' => 1,
            'capabilities' => [],
        ])->assertOk()
            ->assertJsonPath('data.update_required', false)
            ->assertJsonPath('data.is_force_update', false)
            ->assertJsonPath('data.client_compatible', false);
    }

    public function test_invalid_active_release_can_never_trap_clients_behind_a_broken_update_link(): void
    {
        $this->insertVersion('android', '3.1.0', 31, null, false, 'play');
        DB::table('app_versions')->insert([
            'platform' => 'android',
            'distribution_channel' => 'play',
            'version_name' => '9.0.0',
            'version_code' => 90,
            'build_number' => null,
            'is_force_update' => true,
            'is_active' => true,
            'download_url' => 'https://example.invalid/not-rokn',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->postJson('/api/v1/app/check-version', [
            'platform' => 'android',
            'version' => 30,
            'distribution_channel' => 'play',
        ])->assertOk()
            ->assertJsonPath('data.update_required', true)
            ->assertJsonPath('data.is_force_update', false)
            ->assertJsonPath('data.latest_version_code', 31)
            ->assertJsonPath(
                'data.download_url',
                'https://play.google.com/store/apps/details?id=com.rokn',
            );

        DB::table('app_versions')->where('version_code', 31)->delete();

        $this->postJson('/api/v1/app/check-version', [
            'platform' => 'android',
            'version' => 30,
            'distribution_channel' => 'play',
        ])->assertOk()
            ->assertJsonPath('data.update_required', false)
            ->assertJsonPath('data.is_force_update', false)
            ->assertJsonPath('data.policy_configured', false)
            ->assertJsonMissingPath('data.download_url');
    }

    public function test_unassigned_release_is_not_a_fallback_for_an_invalid_channel_row(): void
    {
        DB::table('app_versions')->insert([
            [
                'platform' => 'android',
                'distribution_channel' => 'play',
                'version_name' => '9.0.0',
                'version_code' => 90,
                'build_number' => null,
                'is_force_update' => true,
                'is_active' => true,
                'download_url' => 'https://example.invalid/not-rokn',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'platform' => 'android',
                'distribution_channel' => null,
                'version_name' => '3.2.0',
                'version_code' => 32,
                'build_number' => null,
                'is_force_update' => false,
                'is_active' => true,
                'download_url' => 'https://play.google.com/store/apps/details?id=com.rokn',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $this->postJson('/api/v1/app/check-version', [
            'platform' => 'android',
            'version' => 30,
            'distribution_channel' => 'play',
        ])->assertOk()
            ->assertJsonPath('data.update_required', false)
            ->assertJsonPath('data.policy_configured', false)
            ->assertJsonPath('data.is_force_update', false)
            ->assertJsonMissingPath('data.download_url');
    }

    public function test_launch_readiness_requires_an_active_valid_release_for_each_declared_channel(): void
    {
        config()->set('mobile_contract.launch_channels', ['direct']);
        $policy = app(AppReleasePolicyService::class);

        $this->assertFalse($policy->launchReadiness()['ready']);
        $this->insertVersion('android', '3.1.0', 31, null, false, 'direct');

        $readiness = $policy->launchReadiness();
        $this->assertTrue($readiness['ready']);
        $this->assertTrue($readiness['channels']['direct']['ready']);
    }

    public function test_direct_release_bootstrap_is_validated_active_and_idempotent(): void
    {
        config([
            'app.env' => 'production',
            'mobile_contract.launch_channels' => ['direct'],
        ]);
        $arguments = [
            '--version-name' => '1.0.0',
            '--version-code' => 1,
            '--download-url' => 'https://rokn.app/downloads/Rokn-direct.apk',
            '--activate' => true,
        ];

        $this->artisan('app-release:bootstrap-direct', $arguments)->assertSuccessful();
        $this->artisan('app-release:bootstrap-direct', $arguments)->assertSuccessful();

        $this->assertDatabaseCount('app_versions', 1);
        $this->assertDatabaseHas('app_versions', [
            'platform' => 'android',
            'distribution_channel' => 'direct',
            'version_name' => '1.0.0',
            'version_code' => 1,
            'is_active' => true,
            'is_force_update' => false,
            'download_url' => 'https://rokn.app/downloads/Rokn-direct.apk',
        ]);
        self::assertTrue(app(AppReleasePolicyService::class)->launchReadiness()['ready']);
    }

    public function test_direct_release_bootstrap_never_overwrites_or_downgrades(): void
    {
        config([
            'app.env' => 'production',
            'mobile_contract.launch_channels' => ['direct'],
        ]);
        $this->insertVersion('android', '2.0.0', 20, null, false, 'direct');

        $this->artisan('app-release:bootstrap-direct', [
            '--version-name' => '1.9.0',
            '--version-code' => 19,
            '--download-url' => 'https://rokn.app/downloads/Rokn-old.apk',
            '--activate' => true,
        ])->assertExitCode(1);
        $this->artisan('app-release:bootstrap-direct', [
            '--version-name' => '2.1.0',
            '--version-code' => 21,
            '--download-url' => 'https://example.com/Rokn.apk',
            '--activate' => true,
        ])->assertExitCode(2);

        $this->assertDatabaseCount('app_versions', 1);
        $this->assertDatabaseHas('app_versions', [
            'distribution_channel' => 'direct',
            'version_code' => 20,
            'version_name' => '2.0.0',
        ]);
    }

    public function test_public_links_update_checks_and_activation_share_release_eligibility(): void
    {
        $this->insertVersion('android', '1.0.0', 10, null, false, 'direct');
        $validUrl = 'https://rokn.app/downloads/Rokn.apk';
        $writer = app(AppReleaseAuthoringService::class);
        $links = app(AppReleaseChannelService::class);

        foreach ([
            ['platform' => 'ios', 'version_code' => 99, 'build_number' => 99],
            ['platform' => 'android', 'version_code' => null, 'build_number' => null],
            ['platform' => 'android', 'version_code' => 0, 'build_number' => null],
            ['platform' => 'android', 'version_code' => 99, 'build_number' => null, 'download_url' => 'https://example.com/wrong.apk'],
        ] as $facts) {
            $id = DB::table('app_versions')->insertGetId($facts + [
                'distribution_channel' => 'direct', 'version_name' => '9.0.0',
                'is_active' => true, 'is_force_update' => true,
                'download_url' => 'https://rokn.app/downloads/incomplete.apk',
                'created_at' => now(), 'updated_at' => now(),
            ]);
            AppReleaseChannelService::invalidate();
            self::assertSame($validUrl, $links->urls()['direct']);
            $this->postJson('/api/v1/app/check-version', [
                'platform' => 'android', 'version' => 9, 'distribution_channel' => 'direct',
            ])->assertOk()->assertJsonPath('data.latest_version_code', 10)
                ->assertJsonPath('data.download_url', $validUrl)
                ->assertJsonPath('data.is_force_update', false);

            DB::table('app_versions')->where('id', $id)->update(['is_active' => false]);
            $release = AppVersion::query()->findOrFail($id);
            self::assertFalse($writer->toggleActive($id, AppVersionEditorVersion::for($release)));
            self::assertFalse($release->fresh()->is_active);
            DB::table('app_versions')->where('id', $id)->delete();
        }

        DB::table('app_versions')->delete();
        AppReleaseChannelService::invalidate();
        self::assertNull($links->urls()['direct']);
    }

    private function insertVersion(
        string $platform,
        string $name,
        ?int $code,
        ?int $build,
        bool $force,
        ?string $channel = null,
    ): void {
        DB::table('app_versions')->insert([
            'platform' => $platform,
            'distribution_channel' => $channel,
            'version_name' => $name,
            'version_code' => $code,
            'build_number' => $build,
            'is_force_update' => $force,
            'is_active' => true,
            'download_url' => match ($channel) {
                'appstore' => 'https://apps.apple.com/app/id6819903074',
                'direct' => 'https://rokn.app/downloads/Rokn.apk',
                default => $platform === 'ios'
                    ? 'https://apps.apple.com/app/id6819903074'
                    : 'https://play.google.com/store/apps/details?id=com.rokn',
            },
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
