<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Database\Events\QueryExecuted;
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
