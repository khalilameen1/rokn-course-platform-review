<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Console\Commands\ProductionPreflight;
use App\Filament\Pages\ProductOperations;
use App\Http\Middleware\RequireAdminMfa;
use App\Jobs\RecordQueueHeartbeat;
use App\Models\Setting;
use App\Models\User;
use App\Services\ProductionCapabilityService;
use App\Services\ProductSchemaReadiness;
use App\Services\RecoveryCheckpointService;
use App\Services\RecoveryEvidenceService;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Tests\Support\AppleClientSigningFixture;
use Tests\TestCase;

final class ProductionCapabilityTest extends TestCase
{
    use RefreshDatabase;

    private const REQUIRED_QUEUES = ['default', 'notifications', 'ai-chat', 'ai-feedback', 'webhooks'];

    private string $backupEvidencePath;

    private string $restoreEvidencePath;

    protected function setUp(): void
    {
        parent::setUp();
        config(['operations.health_token' => 'test-health-token']);

        $androidFingerprint = implode(':', array_fill(0, 32, 'AB'));
        $firebaseCredentials = base64_encode(json_encode([
            'project_id' => 'rokn-production',
            'client_email' => 'firebase-admin@rokn-production.iam.gserviceaccount.com',
            'private_key' => '-----BEGIN'." PRIVATE KEY-----\nfixture\n-----END"." PRIVATE KEY-----\n",
        ], JSON_THROW_ON_ERROR));

        DB::table('settings')->insert([
            'bunny_enabled' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('packages')->insert([
            'name_ar' => 'باقة اختبار',
            'name_en' => 'Test pack',
            'price' => 600,
            'coins' => 600,
            'is_active' => true,
            'direct_enabled' => true,
            'google_product_id' => 'rokn.coins.600',
            'apple_product_id' => 'rokn.coins.600',
            'google_enabled' => true,
            'apple_enabled' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $googleStoreCredentials = base64_encode(json_encode([
            'client_email' => 'play-verifier@rokn-production.iam.gserviceaccount.com',
            'private_key' => '-----BEGIN'." PRIVATE KEY-----\nfixture\n-----END"." PRIVATE KEY-----\n",
        ], JSON_THROW_ON_ERROR));
        $appleStoreKey = base64_encode(
            '-----BEGIN'." PRIVATE KEY-----\nfixture\n-----END"." PRIVATE KEY-----\n"
        );

        config([
            'app.env' => 'production',
            'services.chatwoot' => ['url' => 'https://support.example.test', 'account_id' => 7, 'report_inbox_id' => 9,
                'website_token' => 'fixture-site', 'identity_secret' => 'fixture-identity',
                'api_token' => 'fixture-api', 'report_webhook_secret' => 'fixture-webhook'],
            'cache.default' => 'array',
            'queue.default' => 'redis',
            'bunny.stream_api_key' => 'stream-secret',
            'bunny.library_id' => '1234',
            'bunny.cdn_hostname' => 'media-fixture.b-cdn.net',
            'bunny.token_auth_key' => 'signing-secret',
            'bunny.storage_zone' => 'production-assets',
            'bunny.storage_password' => 'storage-secret',
            'bunny.storage_cdn_hostname' => 'asset-fixture.b-cdn.net',
            'bunny.storage_token_auth_key' => 'asset-signing-secret',
            'bunny.connect_timeout_seconds' => 15,
            'bunny.upload_timeout_seconds' => 3600,
            'kashier.mode' => 'live',
            'kashier.live.api_key' => 'payment-secret',
            'kashier.live.secret_key' => 'dashboard-secret',
            'kashier.live.mid' => 'MID-1',
            'kashier.live.base_url' => 'https://checkout.kashier.io',
            'store_billing.google.package_name' => 'com.rokn',
            'store_billing.google.credentials_base64' => $googleStoreCredentials,
            'store_billing.google.rtdn_audience' => 'https://api.production.test/api/store-notifications/google',
            'store_billing.google.rtdn_service_account_email' => 'play-rtdn@production.test',
            'store_billing.apple.bundle_id' => 'com.rokn',
            'store_billing.apple.issuer_id' => '00000000-0000-0000-0000-000000000000',
            'store_billing.apple.key_id' => 'ABCDEFGHIJ',
            'store_billing.apple.private_key_base64' => $appleStoreKey,
            'store_billing.apple.root_certificate_sha256' => [str_repeat('a', 64)],
            'openrouter.api_key' => 'ai-secret',
            'openrouter.default_model' => 'provider/model',
            'openrouter.allowed_models' => ['provider/model'],
            'openrouter.global_daily_request_limit' => 100,
            'openrouter.global_daily_token_budget' => 10000,
            'openrouter.global_monthly_token_budget' => 100000,
            'mail.default' => 'smtp',
            'mail.mailers.smtp.host' => 'smtp.production.test',
            'mail.mailers.smtp.port' => 587,
            'mail.mailers.smtp.username' => 'mailer',
            'mail.mailers.smtp.password' => 'mail-secret',
            'mail.from.address' => 'hello@production.test',
            'firebase.credentials.base64' => $firebaseCredentials,
            'firebase.credentials.file' => storage_path('missing-firebase-fixture.json'),
            'services.google.client_id' => 'google-client',
            'services.google.client_secret' => 'google-secret',
            'services.facebook.client_id' => 'facebook-client',
            'services.facebook.client_secret' => 'facebook-secret',
            'services.facebook.graph_version' => 'v26.0',
            'services.tiktok.client_key' => 'tiktok-client',
            'services.tiktok.client_secret' => 'tiktok-secret',
            'services.apple.client_id' => 'com.rokn',
            'services.apple.team_id' => 'APPLE-TEST-TEAM',
            'services.apple.key_id' => 'APPLE-TEST-KEY',
            'services.apple.key_file' => null,
            'services.apple.private_key_base64' => AppleClientSigningFixture::base64(),
            'social_auth.providers' => ['google', 'facebook', 'tiktok', 'apple'],
            'social_auth.public_api_url' => 'https://rokn.app/api/v1',
            'social_auth.return_urls' => ['rokn://auth'],
            'app_links.android_package' => 'com.rokn',
            'app_links.android_sha256_fingerprints' => [$androidFingerprint],
            'app_links.apple_app_ids' => ['ABCDE12345.com.rokn'],
            'operations.queue_heartbeat_key' => 'test:queue-heartbeat',
            'operations.queue_heartbeat_required_queues' => self::REQUIRED_QUEUES,
            'operations.queue_heartbeat_ttl_seconds' => 600,
            'operations.queue_heartbeat_max_age_seconds' => 180,
            'operations.recovery_encryption_key_id' => 'production-key-v1',
            'operations.recovery_evidence_signing_key' => str_repeat('e', 48),
            'mobile_contract.launch_channels' => ['direct'],
        ]);

        DB::table('app_versions')->insert([
            'platform' => 'android',
            'distribution_channel' => 'direct',
            'version_name' => '1.0.0',
            'version_code' => 1,
            'build_number' => null,
            'is_force_update' => false,
            'is_active' => true,
            'download_url' => 'https://rokn.app/downloads/rokn-1.apk',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->prepareRecoveryEvidence();

        $this->clearQueueHeartbeats();
    }

    private function prepareRecoveryEvidence(): void
    {
        $directory = storage_path('framework/testing/production-capability');
        $suffix = bin2hex(random_bytes(6));
        $this->backupEvidencePath = $directory."/backup-{$suffix}.json";
        $this->restoreEvidencePath = $directory."/restore-{$suffix}.json";
        config([
            'operations.backup_evidence_path' => $this->backupEvidencePath,
            'operations.recovery_evidence_path' => $this->restoreEvidencePath,
        ]);

        $marker = app(RecoveryCheckpointService::class)->checkpoint();
        $common = [
            'marker_generation' => $marker['generation'],
            'encryption_key_id' => 'production-key-v1',
        ];
        $evidence = app(RecoveryEvidenceService::class);
        $snapshotAt = now();
        $evidence->write($this->backupEvidencePath, $common + [
            'snapshot_at' => $snapshotAt->toIso8601String(),
            'provider' => 'test',
        ]);
        $evidence->writeRestoreDrill($this->restoreEvidencePath, $common + [
            'verified_at' => now()->toIso8601String(),
            'snapshot_at' => $snapshotAt->toIso8601String(),
            'checkpoint_at' => $snapshotAt->copy()->subSeconds(30)->toIso8601String(),
            'rto_seconds' => 30,
            'pending_migrations' => 0,
            'migration_plan_fingerprint' => app(ProductSchemaReadiness::class)->migrationPlanFingerprint(),
            'financial_issues' => 0,
            'missing_objects' => 0,
            'orphan_records' => 0,
        ]);
    }

    public function test_both_readiness_gates_use_public_sign_in_hosts_and_runtime_bunny_settings(): void
    {
        $preflight = app(ProductionPreflight::class);
        $urlCheck = new \ReflectionMethod($preflight, 'validSocialPublicApiUrl');
        foreach (['https://rokn.app/api/v1' => true, 'https://rokn.test/api/v1' => false,
            'https://localhost/api/v1' => false, 'https://rokn.app/api/v1?x=1' => false] as $url => $expected) {
            config(['social_auth.public_api_url' => $url]);
            self::assertSame($expected, $urlCheck->invoke($preflight, $url));
            self::assertSame($expected, app(ProductionCapabilityService::class)->report()['capabilities']['social']['callbacks']['ready']);
        }
        config(['social_auth.public_api_url' => 'https://rokn.app/api/v1']);
        $setting = Setting::query()->firstOrFail();
        $setting->forceFill(['bunny_library_id' => '1234', 'bunny_cdn_hostname' => 'video.rokn.app',
            'bunny_api_key_secret' => 'dashboard-stream', 'bunny_security_key_secret' => 'dashboard-signing',
            'bunny_storage_zone_name' => 'rokn-assets', 'bunny_storage_password_secret' => 'dashboard-storage'])->save();
        foreach (['stream_api_key', 'library_id', 'cdn_hostname', 'token_auth_key', 'storage_zone', 'storage_password'] as $key) {
            config(['bunny.'.$key => null]);
        }
        self::assertTrue(app(ProductionCapabilityService::class)->report()['capabilities']['bunny']['ready']);
        $check = new \ReflectionMethod($preflight, 'configurationFailures');
        self::assertSame([], array_values(array_filter($check->invoke($preflight), fn (string $failure): bool => str_starts_with($failure, 'Bunny '))));
    }

    public function test_restore_requires_current_financial_audit_evidence(): void
    {
        $evidence = app(RecoveryEvidenceService::class);
        $restore = $evidence->readSigned($this->restoreEvidencePath);
        self::assertIsArray($restore);
        unset($restore['financial_audit_version']);
        $evidence->write($this->restoreEvidencePath, $restore);

        self::assertSame($restore, $evidence->readSigned($this->restoreEvidencePath));
        $legacy = $evidence->readiness();
        self::assertTrue($legacy['checks']['restore_evidence_signed']);
        self::assertTrue($legacy['checks']['restore_drill_recent']);
        self::assertFalse($legacy['checks']['financial_consistent']);
        self::assertFalse($legacy['ready']);

        $evidence->writeRestoreDrill($this->restoreEvidencePath, $restore);
        $verified = $evidence->readiness();
        self::assertTrue($verified['checks']['financial_consistent']);
        self::assertTrue($verified['ready']);

        $evidence->writeRestoreDrill($this->restoreEvidencePath, array_replace($restore, [
            'financial_issues' => 2,
        ]));
        $failed = $evidence->readiness();
        self::assertTrue($failed['checks']['restore_evidence_signed']);
        self::assertFalse($failed['checks']['financial_consistent']);
        self::assertFalse($failed['ready']);
    }

    public function test_restore_schema_evidence_matches_the_current_release_migration_plan(): void
    {
        $evidence = app(RecoveryEvidenceService::class);
        $before = $evidence->readSigned($this->restoreEvidencePath);
        self::assertIsArray($before);
        self::assertTrue($evidence->readiness()['checks']['schema_current']);

        $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'rokn-release-plan-'.bin2hex(random_bytes(6));
        self::assertTrue(mkdir($directory));
        $migration = '2099_01_01_000001_change_an_existing_table';
        $file = $directory.DIRECTORY_SEPARATOR.$migration.'.php';
        try {
            file_put_contents($file, '<?php // Migration path fixture. The file is never executed.');
            app('migrator')->path($directory);
            $old = $evidence->readiness();
            self::assertTrue($old['checks']['restore_evidence_signed']);
            self::assertFalse($old['checks']['schema_current']);
            self::assertFalse($old['ready']);

            $schema = app(ProductSchemaReadiness::class);
            self::assertSame([$migration], $schema->pendingMigrationNames(DB::connection()));
            $this->artisan('rokn:preflight', ['--schema-only' => true, '--allow-mixed-release' => true])
                ->expectsOutputToContain('The release has 1 pending database migration(s)')
                ->assertFailed();
            $this->artisan('rokn:release-finalize', ['--old-workers-drained' => true])
                ->expectsOutput('Run every forward migration before finalizing overlap backfills.')
                ->assertFailed();

            DB::table('migrations')->insert(['migration' => $migration, 'batch' => 2]);
            self::assertSame([], $schema->pendingMigrationNames(DB::connection()));
            self::assertFalse($evidence->readiness()['checks']['schema_current']);
            $evidence->writeRestoreDrill($this->restoreEvidencePath, array_replace($before, [
                'migration_plan_fingerprint' => $schema->migrationPlanFingerprint(),
            ]));
            self::assertTrue($evidence->readiness()['checks']['schema_current']);
            self::assertTrue($evidence->readiness()['ready']);
        } finally {
            unlink($file);
            rmdir($directory);
        }
    }

    public function test_a_recovery_copy_changes_restore_schema_evidence_without_pending_migrations(): void
    {
        $evidence = app(RecoveryEvidenceService::class);
        $schema = app(ProductSchemaReadiness::class);
        $restore = $evidence->readSigned($this->restoreEvidencePath);
        self::assertIsArray($restore);

        $defaultDatabasePath = database_path();
        $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'rokn-release-source-'.bin2hex(random_bytes(6));
        $migrations = $directory.'/migrations';
        $recovery = $migrations.'/recovery';
        self::assertTrue(mkdir($recovery, 0700, true));
        $migration = '2099_01_01_000001_recover_existing_schema_step';
        $original = $migrations.'/'.$migration.'.php';
        $copy = $recovery.'/'.$migration.'.php';
        $helper = $recovery.'/schema-recovery-helper.php';
        try {
            $this->app->useDatabasePath($directory);
            file_put_contents($original, "<?php\n// Original migration source fixture.\n");
            DB::table('migrations')->insert(['migration' => $migration, 'batch' => 2]);
            $originalFingerprint = $schema->migrationPlanFingerprint();
            $evidence->writeRestoreDrill($this->restoreEvidencePath, array_replace($restore, [
                'migration_plan_fingerprint' => $originalFingerprint,
            ]));
            self::assertTrue($evidence->readiness()['checks']['schema_current']);

            file_put_contents($copy, "<?php\nreturn require __DIR__.'/schema-recovery-helper.php';\n");
            file_put_contents($helper, "<?php\n// Recovery helper source fixture.\n");
            $recoveryFingerprint = $schema->migrationPlanFingerprint();
            self::assertNotSame($originalFingerprint, $recoveryFingerprint);
            self::assertSame([], $schema->pendingMigrationNames(DB::connection()));
            $old = $evidence->readiness();
            self::assertTrue($old['checks']['restore_evidence_signed']);
            self::assertFalse($old['checks']['schema_current']);
            self::assertFalse($old['ready']);

            $evidence->writeRestoreDrill($this->restoreEvidencePath, array_replace($restore, [
                'migration_plan_fingerprint' => $recoveryFingerprint,
            ]));
            self::assertTrue($evidence->readiness()['checks']['schema_current']);
            self::assertTrue($evidence->readiness()['ready']);

            file_put_contents($helper, "<?php\r\n// Recovery helper source fixture.\r\n");
            self::assertSame($recoveryFingerprint, $schema->migrationPlanFingerprint());
            file_put_contents($helper, "<?php\n// Changed recovery helper source.\n");
            self::assertSame([], $schema->pendingMigrationNames(DB::connection()));
            self::assertFalse($evidence->readiness()['checks']['schema_current']);
        } finally {
            $this->app->useDatabasePath($defaultDatabasePath);
            foreach ([$helper, $copy, $original] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            rmdir($recovery);
            rmdir($migrations);
            rmdir($directory);
        }
    }

    public function test_recovery_readiness_uses_the_checkpoint_from_the_restored_backup(): void
    {
        config(['operations.recovery_rpo_minutes' => 15]);
        $evidence = app(RecoveryEvidenceService::class);
        $backup = $evidence->readSigned($this->backupEvidencePath);
        $restore = $evidence->readSigned($this->restoreEvidencePath);
        self::assertIsArray($backup);
        self::assertIsArray($restore);
        $snapshot = now()->subHours(3);
        $evidence->write($this->backupEvidencePath, array_replace($backup, ['rpo_seconds' => 30]));
        $evidence->write($this->restoreEvidencePath, array_replace($restore, [
            'snapshot_at' => $snapshot->toIso8601String(),
            'checkpoint_at' => $snapshot->copy()->subHours(2)->toIso8601String(),
            'rpo_seconds' => 30,
        ]));

        $readiness = $evidence->readiness();

        self::assertTrue($readiness['checks']['backup_recent']);
        self::assertTrue($readiness['checks']['restore_drill_recent']);
        self::assertFalse($readiness['checks']['rpo_verified']);
        self::assertSame(7200, $readiness['rpo_seconds']);
        self::assertFalse($readiness['ready']);
    }

    public function test_default_queue_heartbeat_alone_cannot_make_launch_ready(): void
    {
        $heartbeat = new RecordQueueHeartbeat('default');
        self::assertSame('default', $heartbeat->queue);
        $heartbeat->handle();

        $report = app(ProductionCapabilityService::class)->report();

        self::assertFalse($report['ready']);
        self::assertTrue($report['capabilities']['queue']['queues']['default']['ready']);
        self::assertFalse($report['capabilities']['queue']['queues']['notifications']['ready']);
        self::assertFalse($report['capabilities']['queue']['queues']['ai-chat']['ready']);
        self::assertFalse($report['capabilities']['queue']['queues']['ai-feedback']['ready']);
        self::assertFalse($report['capabilities']['queue']['queues']['webhooks']['ready']);
        self::assertNotNull(Cache::get('test:queue-heartbeat'));

        $this->getJson('/api/health/launch-ready', ['X-Health-Token' => 'test-health-token'])
            ->assertStatus(503)
            ->assertJsonPath('checks.queue', false);
    }

    public function test_social_callback_query_blocks_readiness_with_otherwise_valid_services(): void
    {
        $this->recordAllQueueHeartbeats();
        config(['social_auth.public_api_url' => 'https://rokn.app/api/v1?lang=ar']);

        $report = app(ProductionCapabilityService::class)->report();

        self::assertTrue($report['capabilities']['bunny']['ready']);
        self::assertFalse($report['capabilities']['social']['callbacks']['ready']);
        self::assertFalse($report['ready']);
    }

    public function test_launch_details_need_the_health_token(): void
    {
        $this->recordAllQueueHeartbeats();

        foreach ([[], ['X-Health-Token' => 'wrong-token']] as $headers) {
            $this->getJson('/api/health/launch-ready', $headers)
                ->assertOk()
                ->assertJsonPath('status', 'launch_ready')
                ->assertJsonMissingPath('checks')
                ->assertJsonMissingPath('optional_checks')
                ->assertJsonMissingPath('data.mobile_release');
        }
        config(['operations.health_token' => '']);
        $this->getJson('/api/health/launch-ready', ['X-Health-Token' => ''])
            ->assertJsonMissingPath('checks');
    }

    public function test_dashboard_and_deployment_gate_use_the_same_release_schema_without_requiring_external_monitoring(): void
    {
        $this->recordAllQueueHeartbeats();
        Queue::fake();
        config(['nightwatch.enabled' => false, 'sentry.dsn' => null]);
        $this->withoutMiddleware(RequireAdminMfa::class)->actingAs(
            User::query()->forceCreate(['role' => 'admin', 'active' => true]),
            'web'
        );

        $this->getJson('/api/health/launch-ready')->assertOk()->assertJsonPath('status', 'launch_ready');
        $this->get(ProductOperations::getUrl(panel: 'operations'))->assertOk()->assertSee('الفحوص الآلية مكتملة')->assertDontSee('جاهز للإطلاق');

        Schema::rename('saved_folders', 'saved_folders_previous_release');
        Cache::forget(app(ProductSchemaReadiness::class)->cacheKey(launch: true));

        $this->getJson('/api/health/ready')->assertOk();
        $this->getJson('/api/health/launch-ready', ['X-Health-Token' => 'test-health-token'])
            ->assertServiceUnavailable()->assertJsonPath('checks.product_schema', false);
        $this->get(ProductOperations::getUrl(panel: 'operations'))->assertOk()->assertSee('الفحوص الآلية ناقصة')->assertDontSee('الفحوص الآلية مكتملة');
        $this->artisan('rokn:preflight', ['--schema-only' => true, '--allow-mixed-release' => true])
            ->expectsOutputToContain('Missing: saved_folders')->assertFailed();
    }

    public function test_release_channel_configuration_agrees_across_health_dashboard_and_preflight(): void
    {
        $this->recordAllQueueHeartbeats();
        Queue::fake();
        $headers = ['X-Health-Token' => 'test-health-token'];
        config(['mobile_contract.launch_channels' => [' Direct ', 'direct']]);

        $this->getJson('/api/health/launch-ready', $headers)->assertOk()
            ->assertJsonPath('data.mobile_release.required_channels', ['direct'])
            ->assertJsonPath('data.mobile_release.unsupported_channels', [])
            ->assertJsonPath('checks.app_links_android', true);

        config(['mobile_contract.launch_channels' => [' Direct ', 'direct', 'appst0re']]);
        $this->getJson('/api/health/launch-ready', $headers)->assertServiceUnavailable()
            ->assertJsonPath('checks.mobile_release', false)
            ->assertJsonPath('data.mobile_release.required_channels', ['direct'])
            ->assertJsonPath('data.mobile_release.unsupported_channels', ['appst0re'])
            ->assertJsonPath('data.mobile_release.channels.direct.ready', true);
        $this->getJson('/api/health/ready')->assertOk();

        $this->withoutMiddleware(RequireAdminMfa::class)->actingAs(
            User::query()->forceCreate(['role' => 'admin', 'active' => true]),
            'web'
        );
        $this->get(ProductOperations::getUrl(panel: 'operations'))->assertOk()
            ->assertSee('الفحوص الآلية ناقصة')
            ->assertSee('إعداد قنوات الإصدار فيه قناة غير معروفة');
        $this->artisan('rokn:preflight', ['--configuration-only' => true])
            ->expectsOutputToContain('MOBILE_RELEASE_REQUIRED_CHANNELS contains unsupported channels')
            ->assertFailed();
    }

    public function test_load_balancer_probes_do_not_consume_the_api_quota(): void
    {
        $this->recordAllQueueHeartbeats();
        RateLimiter::for('api', fn () => Limit::perMinute(1)->by('shared-probe-ip'));

        $this->getJson('/api/health/launch-ready')->assertOk();
        $this->getJson('/api/health/launch-ready')->assertTooManyRequests();
        foreach (range(1, 3) as $_) {
            $this->getJson('/api/health/live')->assertOk()->assertJsonPath('status', 'ok');
            $this->getJson('/api/health/ready')->assertOk()->assertJsonPath('status', 'ready');
        }
    }

    public function test_liveness_does_not_depend_on_database_or_the_cache(): void
    {
        $database = DB::getFacadeRoot();
        $cache = Cache::getFacadeRoot();
        DB::shouldReceive('select')->never();
        Cache::shouldReceive('remember')->never();
        try {
            $this->getJson('/api/health/live')->assertOk()->assertJsonPath('status', 'ok');
        } finally {
            DB::swap($database);
            Cache::swap($cache);
        }
    }

    public function test_liveness_stays_up_in_laravel_maintenance_but_traffic_readiness_does_not(): void
    {
        $maintenance = $this->app->maintenanceMode();
        $maintenance->activate(['retry' => 45]);
        try {
            $this->getJson('/api/health/live')->assertOk()->assertJsonPath('status', 'ok');
            $this->getJson('/api/health/ready')->assertServiceUnavailable();
            $this->getJson('/api/health/launch-ready')->assertServiceUnavailable();
        } finally {
            $maintenance->deactivate();
        }
    }

    public function test_complete_contract_requires_completed_heartbeat_on_every_queue(): void
    {
        $this->recordAllQueueHeartbeats();

        $report = app(ProductionCapabilityService::class)->report();

        self::assertTrue($report['ready']);
        self::assertTrue($report['capabilities']['bunny']['stream']['ready']);
        self::assertTrue($report['capabilities']['bunny']['upload']['ready']);
        self::assertTrue($report['capabilities']['bunny']['playback']['ready']);
        self::assertTrue($report['capabilities']['bunny']['signing']['ready']);
        self::assertTrue($report['capabilities']['bunny']['assets']['ready']);
        self::assertTrue($report['capabilities']['payment']['ready']);
        self::assertTrue($report['capabilities']['payment']['kashier']['ready']);
        self::assertTrue($report['capabilities']['payment']['google_play']['ready']);
        self::assertTrue($report['capabilities']['payment']['app_store']['ready']);
        self::assertTrue($report['capabilities']['ai']['ready']);
        self::assertTrue($report['capabilities']['mail']['ready']);
        self::assertTrue($report['capabilities']['push']['ready']);
        self::assertTrue($report['capabilities']['social']['ready']);
        self::assertTrue($report['capabilities']['social']['google']['ready']);
        self::assertTrue($report['capabilities']['social']['facebook']['ready']);
        self::assertTrue($report['capabilities']['social']['tiktok']['ready']);
        self::assertTrue($report['capabilities']['social']['apple']['ready']);
        self::assertTrue($report['capabilities']['social']['callbacks']['ready']);
        self::assertTrue($report['capabilities']['app_links']['ready']);
        self::assertTrue($report['capabilities']['app_links']['android']['ready']);
        self::assertTrue($report['capabilities']['app_links']['apple']['ready']);
        self::assertTrue($report['capabilities']['queue']['ready']);
        self::assertSame(self::REQUIRED_QUEUES, $report['capabilities']['queue']['required_queues']);
        foreach (self::REQUIRED_QUEUES as $queue) {
            self::assertTrue($report['capabilities']['queue']['queues'][$queue]['ready']);
        }

        $response = $this->getJson('/api/health/launch-ready', ['X-Health-Token' => 'test-health-token'])->assertOk();
        $response->assertJsonPath('status', 'launch_ready')
            ->assertJsonPath('checks.bunny_assets', true)
            ->assertJsonPath('checks.payment_kashier', true)
            ->assertJsonMissingPath('checks.payment_google_play')
            ->assertJsonMissingPath('checks.payment_app_store')
            ->assertJsonPath('optional_checks.payment_google_play', true)
            ->assertJsonPath('optional_checks.payment_app_store', true)
            ->assertJsonPath('checks.queue', true)
            ->assertJsonPath('checks.mail', true)
            ->assertJsonPath('checks.push', true)
            ->assertJsonPath('checks.social_facebook', true)
            ->assertJsonPath('checks.social_tiktok', true)
            ->assertJsonPath('checks.app_links_android', true)
            ->assertJsonMissingPath('checks.app_links_apple')
            ->assertJsonPath('optional_checks.app_links_apple', true)
            ->assertJsonMissing(['reason'])
            ->assertDontSee('stream-secret')
            ->assertDontSee('payment-secret')
            ->assertDontSee('dashboard-secret')
            ->assertDontSee('ai-secret')
            ->assertDontSee('mail-secret')
            ->assertDontSee('facebook-secret')
            ->assertDontSee('tiktok-secret')
            ->assertDontSee('PRIVATE KEY');
    }

    public function test_missing_or_stale_worker_heartbeat_fails_readiness(): void
    {
        Cache::put('test:queue-heartbeat', now()->subMinutes(10)->toIso8601String(), 600);

        $report = app(ProductionCapabilityService::class)->report();
        self::assertFalse($report['ready']);
        self::assertFalse($report['capabilities']['queue']['ready']);

        // Worker failure blocks launch diagnostics, but must not evict every
        // web instance from a load balancer and turn degradation into outage.
        $this->getJson('/api/health/launch-ready', ['X-Health-Token' => 'test-health-token'])
            ->assertStatus(503)
            ->assertJsonPath('checks.queue', false);
        $this->getJson('/api/health/ready')
            ->assertOk()
            ->assertJsonPath('status', 'ready')
            ->assertJsonMissingPath('checks.queue');
    }

    public function test_playback_signing_is_an_independent_required_capability(): void
    {
        $this->recordAllQueueHeartbeats();
        config(['bunny.token_auth_key' => null]);

        $report = app(ProductionCapabilityService::class)->report();

        self::assertTrue($report['capabilities']['bunny']['stream']['ready']);
        self::assertTrue($report['capabilities']['bunny']['playback']['ready']);
        self::assertFalse($report['capabilities']['bunny']['signing']['ready']);
        self::assertFalse($report['ready']);
    }

    public function test_storage_delivery_is_an_independent_required_capability(): void
    {
        $this->recordAllQueueHeartbeats();
        config(['bunny.storage_token_auth_key' => null]);

        $report = app(ProductionCapabilityService::class)->report();

        self::assertTrue($report['capabilities']['bunny']['playback']['ready']);
        self::assertFalse($report['capabilities']['bunny']['assets']['ready']);
        self::assertFalse($report['ready']);

        $this->getJson('/api/health/launch-ready', ['X-Health-Token' => 'test-health-token'])
            ->assertServiceUnavailable()
            ->assertJsonPath('checks.bunny_assets', false);
    }

    public function test_missing_transactional_mail_credentials_block_launch(): void
    {
        $this->recordAllQueueHeartbeats();
        config(['mail.mailers.smtp.password' => null]);

        $report = app(ProductionCapabilityService::class)->report();

        self::assertFalse($report['capabilities']['mail']['ready']);
        self::assertFalse($report['ready']);
        $this->getJson('/api/health/launch-ready', ['X-Health-Token' => 'test-health-token'])
            ->assertStatus(503)
            ->assertJsonPath('checks.mail', false);
    }

    public function test_chatwoot_configuration_blocks_launch_but_not_traffic_without_contacting_provider(): void
    {
        Http::preventStrayRequests();
        Http::fake([]);
        $this->recordAllQueueHeartbeats();
        $headers = ['X-Health-Token' => 'test-health-token'];
        $this->getJson('/api/health/launch-ready', $headers)->assertOk()->assertJsonPath('checks.chatwoot', true);
        config(['services.chatwoot.report_webhook_secret' => null]);
        $this->getJson('/api/health/launch-ready', $headers)->assertServiceUnavailable()->assertJsonPath('checks.chatwoot', false);
        $this->getJson('/api/health/ready')->assertOk()->assertJsonMissingPath('checks.chatwoot');
        Http::assertNothingSent();
    }

    public function test_missing_push_credentials_block_launch(): void
    {
        $this->recordAllQueueHeartbeats();
        config([
            'firebase.credentials.base64' => 'not-base64',
            'firebase.credentials.file' => storage_path('missing-firebase-fixture.json'),
        ]);

        $report = app(ProductionCapabilityService::class)->report();

        self::assertFalse($report['capabilities']['push']['ready']);
        self::assertFalse($report['ready']);
        $this->getJson('/api/health/launch-ready', ['X-Health-Token' => 'test-health-token'])
            ->assertServiceUnavailable()
            ->assertJsonPath('checks.push', false);
    }

    public function test_each_social_provider_and_callback_contract_blocks_launch_independently(): void
    {
        $this->recordAllQueueHeartbeats();
        config([
            'services.facebook.graph_version' => 'v19.0',
            'services.tiktok.client_secret' => null,
            'services.apple.client_id' => null,
            'social_auth.public_api_url' => 'http://localhost/api/v1',
        ]);

        $report = app(ProductionCapabilityService::class)->report();

        self::assertTrue($report['capabilities']['social']['google']['ready']);
        self::assertFalse($report['capabilities']['social']['facebook']['ready']);
        self::assertFalse($report['capabilities']['social']['tiktok']['ready']);
        self::assertFalse($report['capabilities']['social']['apple']['ready']);
        self::assertFalse($report['capabilities']['social']['callbacks']['ready']);
        self::assertFalse($report['ready']);

        $this->getJson('/api/health/launch-ready', ['X-Health-Token' => 'test-health-token'])
            ->assertServiceUnavailable()
            ->assertJsonPath('checks.social_google', true)
            ->assertJsonPath('checks.social_facebook', false)
            ->assertJsonPath('checks.social_tiktok', false)
            ->assertJsonPath('checks.social_apple', false)
            ->assertJsonPath('checks.social_callbacks', false);
    }

    public function test_undeclared_social_providers_are_visible_without_blocking_launch(): void
    {
        $this->recordAllQueueHeartbeats();
        config([
            'social_auth.providers' => ['google'],
            'services.facebook.client_id' => null,
            'services.facebook.client_secret' => null,
            'services.tiktok.client_key' => null,
            'services.tiktok.client_secret' => null,
            'services.apple.client_id' => null,
        ]);

        $report = app(ProductionCapabilityService::class)->report();

        self::assertTrue($report['capabilities']['social']['ready']);
        self::assertSame(['google'], $report['capabilities']['social']['declared_providers']);
        self::assertFalse($report['capabilities']['social']['facebook']['required']);

        $this->getJson('/api/health/launch-ready', ['X-Health-Token' => 'test-health-token'])
            ->assertOk()
            ->assertJsonPath('checks.social_google', true)
            ->assertJsonMissingPath('checks.social_facebook')
            ->assertJsonPath('optional_checks.social_facebook', false)
            ->assertJsonPath('optional_checks.social_tiktok', false)
            ->assertJsonPath('optional_checks.social_apple', false);
    }

    public function test_android_package_with_hyphen_cannot_advertise_working_app_links(): void
    {
        config(['app_links.android_package' => 'com.rokn-learning']);

        $report = app(ProductionCapabilityService::class)->report();
        self::assertFalse($report['capabilities']['app_links']['android']['ready']);
        $this->get('/.well-known/assetlinks.json')->assertNotFound();
    }

    public function test_direct_launch_requires_android_but_not_apple_domain_association(): void
    {
        $this->recordAllQueueHeartbeats();
        config([
            'app_links.android_sha256_fingerprints' => [],
            'app_links.apple_app_ids' => ['invalid'],
        ]);

        $report = app(ProductionCapabilityService::class)->report();

        self::assertFalse($report['capabilities']['app_links']['android']['ready']);
        self::assertFalse($report['capabilities']['app_links']['apple']['ready']);
        self::assertFalse($report['ready']);
        $this->getJson('/api/health/launch-ready', ['X-Health-Token' => 'test-health-token'])
            ->assertServiceUnavailable()
            ->assertJsonPath('checks.app_links_android', false)
            ->assertJsonMissingPath('checks.app_links_apple')
            ->assertJsonPath('optional_checks.app_links_apple', false);

        config([
            'app_links.android_sha256_fingerprints' => [implode(':', array_fill(0, 32, 'AB'))],
        ]);
        self::assertTrue(app(ProductionCapabilityService::class)->report()['capabilities']['app_links']['ready']);
        $this->getJson('/api/health/launch-ready', ['X-Health-Token' => 'test-health-token'])
            ->assertOk()
            ->assertJsonPath('checks.app_links_android', true)
            ->assertJsonMissingPath('checks.app_links_apple');
    }

    public function test_direct_launch_does_not_require_unreleased_store_billing(): void
    {
        $this->recordAllQueueHeartbeats();
        config([
            'store_billing.google.credentials_base64' => null,
            'store_billing.apple.private_key_base64' => null,
            'app_links.apple_app_ids' => [],
        ]);
        DB::table('packages')->update([
            'google_enabled' => false,
            'apple_enabled' => false,
        ]);

        $report = app(ProductionCapabilityService::class)->report();
        self::assertTrue($report['capabilities']['payment']['ready']);
        self::assertTrue($report['capabilities']['payment']['kashier']['required']);
        self::assertFalse($report['capabilities']['payment']['google_play']['required']);
        self::assertFalse($report['capabilities']['payment']['app_store']['required']);
        self::assertFalse($report['capabilities']['payment']['google_play']['ready']);
        self::assertFalse($report['capabilities']['payment']['app_store']['ready']);

        $this->getJson('/api/health/launch-ready', ['X-Health-Token' => 'test-health-token'])
            ->assertOk()
            ->assertJsonPath('checks.payment_kashier', true)
            ->assertJsonMissingPath('checks.payment_google_play')
            ->assertJsonMissingPath('checks.payment_app_store')
            ->assertJsonPath('optional_checks.payment_google_play', false)
            ->assertJsonPath('optional_checks.payment_app_store', false);
    }

    public function test_play_only_launch_reports_kashier_as_a_required_course_payment_check(): void
    {
        $this->recordAllQueueHeartbeats();
        config(['mobile_contract.launch_channels' => ['play']]);
        DB::table('app_versions')->insert([
            'platform' => 'android', 'distribution_channel' => 'play',
            'version_name' => '1.0.0', 'version_code' => 101, 'build_number' => null,
            'is_force_update' => false, 'is_active' => true,
            'download_url' => 'https://play.google.com/store/apps/details?id=com.rokn',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $headers = ['X-Health-Token' => 'test-health-token'];
        $this->getJson('/api/health/launch-ready', $headers)->assertOk();

        config(['kashier.live.api_key' => null]);
        $this->getJson('/api/health/launch-ready', $headers)->assertServiceUnavailable()
            ->assertJsonPath('checks.payment', false)
            ->assertJsonPath('checks.payment_kashier', false)
            ->assertJsonMissingPath('optional_checks.payment_kashier')
            ->assertJsonPath('checks.payment_google_play', true)
            ->assertJsonMissingPath('checks.payment_app_store')
            ->assertJsonPath('optional_checks.payment_app_store', true);
    }

    public function test_app_store_channel_restores_apple_payment_and_link_gates(): void
    {
        DB::table('packages')->update(['apple_enabled' => false, 'google_enabled' => false]);
        $this->recordAllQueueHeartbeats();
        config([
            'mobile_contract.launch_channels' => ['direct', 'appstore'],
            'app_links.apple_app_ids' => ['invalid'],
        ]);
        DB::table('app_versions')->insert([
            'platform' => 'ios',
            'distribution_channel' => 'appstore',
            'version_name' => '1.0.0',
            'version_code' => null,
            'build_number' => 1,
            'is_force_update' => false,
            'is_active' => true,
            'download_url' => 'https://apps.apple.com/app/id6819903074',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $report = app(ProductionCapabilityService::class)->report();
        self::assertTrue($report['capabilities']['payment']['app_store']['required']);
        self::assertTrue($report['capabilities']['payment']['app_store']['ready']);
        self::assertFalse($report['capabilities']['app_links']['ready']);
        $this->getJson('/api/health/launch-ready', ['X-Health-Token' => 'test-health-token'])
            ->assertServiceUnavailable()
            ->assertJsonPath('checks.payment_app_store', true)
            ->assertJsonPath('checks.app_links_apple', false);
    }

    public function test_legacy_key_only_falls_back_for_the_default_queue(): void
    {
        Cache::put('test:queue-heartbeat', now()->toIso8601String(), 600);
        foreach (array_slice(self::REQUIRED_QUEUES, 1) as $queue) {
            (new RecordQueueHeartbeat($queue))->handle();
        }

        $report = app(ProductionCapabilityService::class)->report();

        self::assertTrue($report['capabilities']['queue']['ready']);
        foreach (self::REQUIRED_QUEUES as $queue) {
            self::assertTrue($report['capabilities']['queue']['queues'][$queue]['ready']);
        }
    }

    public function test_dispatch_command_targets_every_configured_queue(): void
    {
        Queue::fake();

        $this->artisan('ops:dispatch-queue-heartbeats')->assertSuccessful();

        Queue::assertPushed(RecordQueueHeartbeat::class, count(self::REQUIRED_QUEUES));
        foreach (self::REQUIRED_QUEUES as $queue) {
            Queue::assertPushed(
                RecordQueueHeartbeat::class,
                static fn (RecordQueueHeartbeat $job): bool => $job->heartbeatQueue === $queue
                    && $job->queue === $queue
            );
        }
    }

    public function test_heartbeat_dispatch_is_serialized_on_the_single_scheduler(): void
    {
        $schedule = app(ConsoleKernel::class)->resolveConsoleSchedule();
        $event = collect($schedule->events())->first(
            static fn (Event $candidate): bool => str_contains(
                (string) $candidate->command,
                'ops:dispatch-queue-heartbeats'
            )
        );

        self::assertInstanceOf(Event::class, $event);
        // Flex keeps a small memory budget. Running due commands in separate
        // background shells can exhaust the web container, so the scheduler
        // deliberately executes maintenance commands sequentially.
        self::assertFalse($event->runInBackground);
        self::assertTrue($event->withoutOverlapping);
        self::assertTrue($event->onOneServer);
    }

    private function recordAllQueueHeartbeats(): void
    {
        foreach (self::REQUIRED_QUEUES as $queue) {
            $heartbeat = new RecordQueueHeartbeat($queue);
            self::assertSame($queue, $heartbeat->queue);
            $heartbeat->handle();
        }
    }

    private function clearQueueHeartbeats(): void
    {
        Cache::forget('test:queue-heartbeat');
        foreach (self::REQUIRED_QUEUES as $queue) {
            Cache::forget(RecordQueueHeartbeat::cacheKey($queue));
        }
    }
}
