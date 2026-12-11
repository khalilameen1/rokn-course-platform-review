<?php

declare(strict_types=1);

namespace Tests\Feature;

use Composer\InstalledVersions;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class ReleaseCreateMigrationRecoveryTest extends TestCase
{
    private const CONNECTION = 'release_create_recovery_fixture';

    private string $defaultConnection;

    protected function setUp(): void
    {
        parent::setUp();
        $this->defaultConnection = DB::getDefaultConnection();
        config(['database.connections.'.self::CONNECTION => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]]);
        DB::setDefaultConnection(self::CONNECTION);
    }

    protected function tearDown(): void
    {
        DB::purge(self::CONNECTION);
        DB::setDefaultConnection($this->defaultConnection);
        parent::tearDown();
    }

    public function test_chatwoot_recovers_after_create_before_the_ledger_entry(): void
    {
        $migration = '2026_12_07_000004_create_chatwoot_contacts';
        (require database_path("migrations/{$migration}.php"))->up();
        $contact = [
            'user_id' => 12,
            'contact_id' => 19,
            'account' => 'fixture',
            'widget_token' => 'fixture-widget-value',
            'verified_at' => '2026-12-01 00:00:00',
        ];
        DB::table('chatwoot_contacts')->insert($contact);

        self::assertTrue(Schema::hasIndex('chatwoot_contacts', ['user_id'], 'primary'));
        $this->completeMigration($migration);
        self::assertSame($contact, (array) DB::table('chatwoot_contacts')->sole());
        self::assertTrue(Schema::hasIndex('chatwoot_contacts', ['user_id'], 'primary'));
    }

    public function test_broker_accounts_recovers_the_missing_foreign_key_after_create(): void
    {
        $migration = '2026_12_08_000001_create_student_broker_accounts';
        Schema::create('users', fn (Blueprint $table) => $table->id());
        // The MySQL create statement includes the primary key, and Laravel
        // adds the user foreign key in a subsequent statement.
        Schema::create('student_broker_accounts', function (Blueprint $table): void {
            $table->char('realm', 64);
            $table->uuid('subject');
            $table->unsignedBigInteger('user_id');
            $table->primary(['realm', 'subject']);
        });
        $account = ['realm' => 'fixture', 'subject' => '22222222-1111-4444-8888-777777777777', 'user_id' => 3];
        DB::table('users')->insert(['id' => $account['user_id']]);
        DB::table('student_broker_accounts')->insert($account);
        self::assertSame([], Schema::getForeignKeys('student_broker_accounts'));

        $this->completeMigration($migration);
        self::assertSame($account, (array) DB::table('student_broker_accounts')->sole());
        self::assertTrue(Schema::hasIndex('student_broker_accounts', ['realm', 'subject'], 'primary'));
        $foreignKeys = Schema::getForeignKeys('student_broker_accounts');
        self::assertCount(1, $foreignKeys);
        self::assertSame(['user_id'], $foreignKeys[0]['columns']);
        self::assertSame('users', $foreignKeys[0]['foreign_table']);
        self::assertSame(['id'], $foreignKeys[0]['foreign_columns']);
        self::assertSame('cascade', $foreignKeys[0]['on_delete']);
        DB::table('users')->where('id', $account['user_id'])->delete();
        self::assertSame(0, DB::table('student_broker_accounts')->count());
    }

    public static function interruptedBrokerSessionSteps(): array
    {
        return [
            'broker token column exists without its index' => [false],
            'broker session table exists without its expiry index' => [true],
        ];
    }

    #[DataProvider('interruptedBrokerSessionSteps')]
    public function test_broker_session_migration_finishes_the_interrupted_index(bool $sessionsExist): void
    {
        config(['multiple-tokens-auth.table' => 'fixture_api_tokens']);
        Schema::create('fixture_api_tokens', function (Blueprint $table) use ($sessionsExist): void {
            $table->id();
            $session = $table->char('broker_session', 64)->nullable();
            if ($sessionsExist) {
                $session->index();
            }
        });
        $token = ['id' => 1, 'broker_session' => 'owner-session'];
        DB::table('fixture_api_tokens')->insert($token);

        $session = ['session_key' => 'owner-session', 'revoked' => 0, 'expires_at' => '2027-01-01 00:00:00'];
        if ($sessionsExist) {
            Schema::create('student_broker_sessions', function (Blueprint $table): void {
                $table->char('session_key', 64)->primary();
                $table->boolean('revoked')->default(false);
                $table->timestamp('expires_at');
            });
            DB::table('student_broker_sessions')->insert($session);
            self::assertFalse(Schema::hasIndex('student_broker_sessions', ['expires_at']));
        } else {
            self::assertFalse(Schema::hasIndex('fixture_api_tokens', ['broker_session']));
        }

        $this->completeMigration('2026_12_08_000005_bind_api_tokens_to_broker_sessions');
        self::assertSame($token, (array) DB::table('fixture_api_tokens')->sole());
        self::assertTrue(Schema::hasIndex('fixture_api_tokens', 'fixture_api_tokens_broker_session_index'));
        self::assertTrue(Schema::hasIndex('student_broker_sessions', 'student_broker_sessions_expires_at_index'));
        if ($sessionsExist) {
            self::assertSame($session, (array) DB::table('student_broker_sessions')->sole());
        }
        DB::table('fixture_api_tokens')->insert(['broker_session' => $token['broker_session']]);
        self::assertSame(2, DB::table('fixture_api_tokens')->count());
    }

    public static function interruptedReportSteps(): array
    {
        return [
            'conversation table exists before its unique key and cascade' => ['conversation'],
            'reply receipt exists before its cascade' => ['receipt'],
            'support message has only the first Chatwoot column' => ['message'],
        ];
    }

    #[DataProvider('interruptedReportSteps')]
    public function test_report_migration_finishes_the_interrupted_schema_step(string $step): void
    {
        Schema::create('feedback_reports', fn (Blueprint $table) => $table->id());
        DB::table('feedback_reports')->insert(['id' => 11]);
        Schema::create('report_conversations', function (Blueprint $table) use ($step): void {
            $report = $table->foreignId('report_id')->primary();
            $table->char('account_key', 64);
            $table->unsignedBigInteger('inbox_id');
            $table->unsignedBigInteger('conversation_id');
            if ($step !== 'conversation') {
                $report->constrained('feedback_reports')->cascadeOnDelete();
                $table->unique(['account_key', 'conversation_id']);
            }
        });
        $conversation = ['report_id' => 11, 'account_key' => 'fixture', 'inbox_id' => 4, 'conversation_id' => 5];
        DB::table('report_conversations')->insert($conversation);
        if ($step !== 'conversation') {
            Schema::create('report_reply_receipts', function (Blueprint $table) use ($step): void {
                $report = $table->foreignId('report_id');
                $table->unsignedBigInteger('message_id');
                $table->primary(['report_id', 'message_id']);
                if ($step === 'message') {
                    $report->constrained('feedback_reports')->cascadeOnDelete();
                }
            });
            DB::table('report_reply_receipts')->insert(['report_id' => 11, 'message_id' => 6]);
        }
        Schema::create('support_case_messages', function (Blueprint $table) use ($step): void {
            $table->id();
            if ($step === 'message') {
                $table->timestamp('chatwoot_attempted_at')->nullable();
            }
        });
        $expectedAttempt = $step === 'message' ? '2026-12-01 00:00:00' : null;
        DB::table('support_case_messages')->insert(
            ['id' => 9] + ($step === 'message' ? ['chatwoot_attempted_at' => $expectedAttempt] : []),
        );

        $this->completeMigration('2026_12_08_000006_link_report_conversations');
        self::assertSame($conversation, (array) DB::table('report_conversations')->sole());
        self::assertTrue(Schema::hasIndex('report_conversations', ['account_key', 'conversation_id'], 'unique'));
        self::assertTrue(Schema::hasIndex('report_reply_receipts', ['report_id', 'message_id'], 'primary'));
        self::assertTrue(Schema::hasColumns('support_case_messages', ['chatwoot_attempted_at', 'chatwoot_message_id']));
        self::assertSame($expectedAttempt, DB::table('support_case_messages')->where('id', 9)->value('chatwoot_attempted_at'));
        if ($step === 'conversation') {
            DB::table('report_reply_receipts')->insert(['report_id' => 11, 'message_id' => 6]);
        } else {
            self::assertSame(['report_id' => 11, 'message_id' => 6], (array) DB::table('report_reply_receipts')->sole());
        }
        DB::table('feedback_reports')->where('id', 11)->delete();
        self::assertSame(0, DB::table('report_conversations')->count());
        self::assertSame(0, DB::table('report_reply_receipts')->count());
    }

    public function test_sqlite_grant_tenant_change_rolls_back_and_can_repeat_before_the_ledger_entry(): void
    {
        $tables = ['course_codes', 'course_code_usages', 'course_enrollments'];
        foreach ($tables as $tableName) {
            Schema::create($tableName, function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
            });
            DB::table($tableName)->insert(['id' => 1, 'tenant_id' => 17]);
        }
        $migration = '2026_12_08_000007_allow_grants_without_legacy_sqlite_tenant';
        $ddl = require database_path("migrations/{$migration}.php");
        $interrupt = true;
        DB::listen(static function (QueryExecuted $query) use (&$interrupt): void {
            if ($interrupt && str_contains($query->sql, 'alter table "course_codes" add column "legacy_tenant_id"')) {
                $interrupt = false;
                throw new \RuntimeException('Fixture interruption after column creation.');
            }
        });

        try {
            $ddl->up();
            self::fail('The fixture must interrupt the migration after the first DDL statement.');
        } catch (\RuntimeException $exception) {
            self::assertSame('Fixture interruption after column creation.', $exception->getMessage());
        }
        foreach ($tables as $tableName) {
            self::assertFalse(Schema::hasColumn($tableName, 'legacy_tenant_id'));
            self::assertSame(17, (int) DB::table($tableName)->where('id', 1)->value('tenant_id'));
        }

        $ddl->up();
        foreach ($tables as $tableName) {
            DB::table($tableName)->insert(['id' => 2, 'tenant_id' => null]);
        }
        $this->completeMigration($migration);
        foreach ($tables as $tableName) {
            self::assertSame([17, null], DB::table($tableName)->orderBy('id')->pluck('tenant_id')->all());
            self::assertTrue(Schema::hasIndex($tableName, ['tenant_id']));
            self::assertFalse(Schema::hasColumn($tableName, 'legacy_tenant_id'));
        }
    }

    public function test_social_settings_migration_recovers_the_archive_table_unique_key(): void
    {
        $this->createSettingValuesTable(unique: false);
        Schema::create('design_settings', function (Blueprint $table): void {
            $table->id();
            $table->softDeletes();
            foreach (['facebook_url', 'youtube_url', 'instagram_url', 'tiktok_url', 'whatsapp_url', 'telegram_url'] as $name) {
                $table->string($name)->nullable();
            }
        });
        DB::table('design_settings')->insert(['id' => 1, 'facebook_url' => 'https://example.test/social']);

        self::assertFalse(Schema::hasIndex('app_setting_values', ['group', 'name'], 'unique'));
        $this->completeMigration('2026_12_09_000001_move_social_profiles_to_settings');
        self::assertTrue(Schema::hasIndex('app_setting_values', ['group', 'name'], 'unique'));
        self::assertSame('https://example.test/social', $this->settingValue('social_profiles', 'facebook_url'));
        self::assertSame(6, DB::table('app_setting_values')->where('group', 'social_profiles')->count());
    }

    public function test_social_settings_migration_preserves_archived_values_after_one_column_was_removed(): void
    {
        $this->createSettingValuesTable(unique: true);
        Schema::create('design_settings', function (Blueprint $table): void {
            $table->id();
            $table->softDeletes();
            $table->string('youtube_url')->nullable();
        });
        DB::table('design_settings')->insert([
            ['id' => 1, 'youtube_url' => 'https://example.test/current-video'],
            ['id' => 2, 'youtube_url' => 'https://example.test/archive-video'],
        ]);
        $this->insertSettingValue('social_profiles', 'facebook_url', 'https://example.test/current-social');
        $this->insertSettingValue('retired_design_links', '2', [
            'facebook_url' => 'https://example.test/archived-social',
            'youtube_url' => 'https://example.test/old-copied-video',
        ]);

        $this->completeMigration('2026_12_09_000001_move_social_profiles_to_settings');
        self::assertFalse(Schema::hasColumn('design_settings', 'youtube_url'));
        self::assertSame('https://example.test/current-social', $this->settingValue('social_profiles', 'facebook_url'));
        self::assertSame('https://example.test/current-video', $this->settingValue('social_profiles', 'youtube_url'));
        self::assertSame([
            'facebook_url' => 'https://example.test/archived-social',
            'youtube_url' => 'https://example.test/archive-video',
        ], $this->settingValue('retired_design_links', '2'));
    }

    public function test_site_settings_migration_preserves_archived_values_after_one_column_was_removed(): void
    {
        $this->createSettingValuesTable(unique: true);
        Schema::create('settings', function (Blueprint $table): void {
            $table->id();
            $table->string('site_name_en')->nullable();
            $table->string('email')->nullable();
        });
        DB::table('settings')->insert([
            ['id' => 1, 'site_name_en' => 'Previous live name', 'email' => 'current@example.test'],
            ['id' => 2, 'site_name_en' => 'Archived live name', 'email' => null],
        ]);
        $this->insertSettingValue('site', 'site_name_ar', 'الاسم الحالي');
        $this->insertSettingValue('site', 'site_name_en', 'Current dedicated name');
        $this->insertSettingValue('retired_site', '2', [
            'site_name_ar' => 'الاسم المحفوظ',
            'site_name_en' => 'Old copied name',
            'email' => 'archived@example.test',
        ]);

        $this->completeMigration('2026_12_09_000002_move_site_preferences_to_settings');
        self::assertSame([
            'site_name_ar' => 'الاسم المحفوظ',
            'site_name_en' => 'Archived live name',
            'email' => null,
        ], $this->settingValue('retired_site', '2'));
        self::assertFalse(Schema::hasColumn('settings', 'site_name_en'));
        self::assertSame('الاسم الحالي', $this->settingValue('site', 'site_name_ar'));
        self::assertSame('Current dedicated name', $this->settingValue('site', 'site_name_en'));
    }

    private function createSettingValuesTable(bool $unique): void
    {
        Schema::create('app_setting_values', function (Blueprint $table) use ($unique): void {
            $table->id();
            $table->string('group');
            $table->string('name');
            $table->boolean('locked')->default(false);
            $table->json('payload');
            $table->timestamps();
            if ($unique) {
                $table->unique(['group', 'name']);
            }
        });
    }

    private function insertSettingValue(string $group, string $name, mixed $value): void
    {
        DB::table('app_setting_values')->insert([
            'group' => $group,
            'name' => $name,
            'payload' => json_encode($value, JSON_THROW_ON_ERROR),
        ]);
    }

    private function settingValue(string $group, string $name): mixed
    {
        return json_decode(
            DB::table('app_setting_values')->where('group', $group)->where('name', $name)->value('payload'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
    }

    public function test_staff_audit_migration_resumes_after_a_failed_chunk_without_changing_actor_type(): void
    {
        $migration = '2026_12_08_000002_move_staff_audit_to_activity_log';
        Schema::create('users', fn (Blueprint $table) => $table->id());
        DB::table('users')->insert(['id' => 7]);
        (require database_path('migrations/2026_08_07_000001_create_admin_audit_logs_table.php'))->up();
        (require database_path('migrations/2026_10_17_210000_add_changes_to_admin_audit_logs.php'))->up();
        $lunar = InstalledVersions::getInstallPath('lunarphp/core');
        (require $lunar.'/database/migrations/2021_08_17_142630_create_activity_log_table.php')->up();
        DB::table('activity_log')->insert(['log_name' => 'lunar', 'description' => 'Unrelated order history']);
        DB::table('admin_audit_logs')->insert(array_map(static fn (int $id): array => [
            'id' => $id,
            'request_id' => 'staff-request-'.$id,
            'actor_id' => $id === 252 ? null : 7,
            'actor_role' => 'admin',
            'route_name' => 'admin.orders.show',
            'http_method' => 'GET',
            'path' => '/dashboard/orders',
            'request_fields' => '{"filter":"current"}',
            'response_status' => 200,
            'occurred_at' => '2026-12-01 05:30:00',
        ], range(1, 252)));
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER interrupt_staff_transfer
                BEFORE INSERT ON activity_log
                WHEN json_extract(NEW.properties, '$.original_audit_id') = 252
                BEGIN
                    SELECT RAISE(ABORT, 'fixture interrupt during staff transfer');
                END
            SQL);

        try {
            Artisan::call('migrate', [
                '--database' => self::CONNECTION,
                '--path' => ["database/migrations/{$migration}.php"],
                '--force' => true,
            ]);
            self::fail('Expected an interruption in the second staff audit chunk.');
        } catch (QueryException $exception) {
            self::assertStringContainsString('fixture interrupt during staff transfer', $exception->getMessage());
        }

        self::assertSame(0, DB::table('migrations')->where('migration', $migration)->count());
        self::assertSame([251, 252], DB::table('admin_audit_logs')->orderBy('id')->pluck('id')->all());
        self::assertSame(250, DB::table('activity_log')->where('log_name', 'staff')->count());
        DB::unprepared('DROP TRIGGER interrupt_staff_transfer');

        // A future runtime alias must not alter the stored identity chosen by this migration.
        $morphMap = Relation::morphMap();
        try {
            Relation::morphMap(['runtime-staff-actor' => 'App\Models\User'], false);
            $this->completeMigration($migration);
        } finally {
            Relation::morphMap($morphMap, false);
        }

        self::assertFalse(Schema::hasTable('admin_audit_logs'));
        $staff = DB::table('activity_log')->where('log_name', 'staff');
        $ids = (clone $staff)->orderBy('id')->pluck('properties')
            ->map(static fn (string $properties): int => json_decode($properties, true, flags: JSON_THROW_ON_ERROR)['original_audit_id']);
        self::assertSame(range(1, 252), $ids->all());
        $actor = (clone $staff)->where('properties->original_audit_id', 251)->sole();
        self::assertSame(7, $actor->causer_id);
        self::assertSame('App\Models\User', $actor->causer_type);
        self::assertSame(['filter' => 'current'], json_decode($actor->properties, true, flags: JSON_THROW_ON_ERROR)['request_fields']);
        $anonymous = (clone $staff)->where('properties->original_audit_id', 252)->sole();
        self::assertNull($anonymous->causer_id);
        self::assertNull($anonymous->causer_type);
        self::assertSame('Unrelated order history', DB::table('activity_log')->where('log_name', 'lunar')->value('description'));
    }

    private function completeMigration(string $migration): void
    {
        $options = [
            '--database' => self::CONNECTION,
            '--path' => ["database/migrations/{$migration}.php"],
            '--force' => true,
        ];
        for ($attempt = 0; $attempt < 2; $attempt++) {
            self::assertSame(0, Artisan::call('migrate', $options), Artisan::output());
            self::assertSame(1, DB::table('migrations')->where('migration', $migration)->count());
        }
    }
}
