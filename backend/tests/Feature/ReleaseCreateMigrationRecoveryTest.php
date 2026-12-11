<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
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
