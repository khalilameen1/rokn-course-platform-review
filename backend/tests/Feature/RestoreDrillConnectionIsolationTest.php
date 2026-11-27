<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Console\Commands\VerifyRestoreDrill;
use App\Services\RecoveryEvidenceService;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;

final class RestoreDrillConnectionIsolationTest extends TestCase
{
    #[DataProvider('connectionCases')]
    public function test_mysql_client_and_laravel_share_a_resolved_single_endpoint(?string $url): void
    {
        $source = [
            'driver' => 'mysql',
            'url' => $url,
            'host' => 'fallback.invalid',
            'port' => 3306,
            'database' => 'fallback_primary',
            'username' => 'fallback_user',
            'password' => 'fixture-only',
            'read' => ['host' => 'production-reader.invalid', 'database' => 'production'],
            'write' => ['host' => 'production-writer.invalid', 'database' => 'production'],
        ];
        config(['database.connections.mysql' => $source]);
        $method = new ReflectionMethod(VerifyRestoreDrill::class, 'mysqlConnectionConfig');
        $resolved = $method->invoke(app(VerifyRestoreDrill::class));

        self::assertSame($url === null ? 'fallback_primary' : 'url_primary', $resolved['database']);
        self::assertSame($url === null ? 'fallback.invalid' : 'url-host.invalid', $resolved['host']);
        self::assertSame($url === null ? 'fallback_user' : 'url_user', $resolved['username']);
        self::assertArrayNotHasKey('url', $resolved);
        self::assertArrayNotHasKey('read', $resolved);
        self::assertArrayNotHasKey('write', $resolved);
        self::assertSame($source, config('database.connections.mysql'));

        config(['database.connections.restore_verify' => [...$resolved, 'database' => 'rokn_restore_verify_fixture']]);
        try {
            $connection = DB::connection('restore_verify');
            self::assertSame('rokn_restore_verify_fixture', $connection->getDatabaseName());
            self::assertSame($resolved['host'], $connection->getConfig('host'));
            self::assertArrayNotHasKey('read', $connection->getConfig());
            self::assertArrayNotHasKey('write', $connection->getConfig());
        } finally {
            DB::purge('restore_verify');
        }
    }

    public static function connectionCases(): array
    {
        // Deliberately synthetic credentials, assembled rather than committed
        // as a credential-bearing URL. The parser still receives a full URL.
        $url = implode('', ['mysql://', 'url_user', ':fixture-only@url-host.invalid:3307/url_primary']);

        return [
            'individual fields' => [null],
            'DATABASE_URL overrides fallback fields' => [$url],
            'URL query options cannot reintroduce replicas' => [$url.'?read[database]=production&write[database]=production'],
        ];
    }

    public function test_resolved_primary_name_is_rejected_before_any_restore(): void
    {
        $dump = storage_path('fixture.sql');
        File::put($dump, '-- fixture only');
        config(['database.connections.mysql.url' => implode('', [
            'mysql://', 'fixture', ':fixture-only@unused.invalid/rokn_restore_verify_primary',
        ])]);

        $this->artisan('ops:verify-restore', [
            '--dump' => $dump,
            '--database' => 'rokn_restore_verify_primary',
            '--confirm' => 'RESTORE_rokn_restore_verify_primary',
        ])->expectsOutput('Refusing to restore over the configured primary database.')->assertFailed();
    }

    #[DataProvider('restoreDatabaseOwnershipCases')]
    public function test_restore_only_cleans_up_a_database_it_created(
        bool $databaseExists,
        bool $keep,
        array $expectedCommands,
        bool $compressed = false,
    ): void {
        Storage::fake('local');
        config([
            'database.connections.mysql.url' => null,
            'database.connections.mysql.host' => 'restore-host.invalid',
            'database.connections.mysql.unix_socket' => '',
            'database.connections.mysql.database' => 'primary',
            'operations.disaster_recovery_mode' => true,
            'operations.recovery_evidence_disk' => 'local',
            'operations.recovery_evidence_signing_key' => str_repeat('x', 48),
            'operations.backup_evidence_path' => 'recovery/backup.json',
            'operations.recovery_evidence_path' => 'recovery/restore.json',
        ]);
        $dump = storage_path($compressed ? 'fixture.sql.gz' : 'fixture.sql');
        File::put($dump, $compressed ? gzencode('-- fixture only') : '-- fixture only');
        $evidence = app(RecoveryEvidenceService::class);
        $evidence->write('recovery/backup.json', ['artifact_sha256' => hash_file('sha256', $dump)]);
        $previousEvidence = ['pending_migrations' => 0];
        $evidence->write('recovery/restore.json', $previousEvidence);

        $commands = [];
        Process::preventStrayProcesses();
        $importError = $compressed ? 'gzip: unexpected end of file' : 'import failed';
        Process::fake(static function (PendingProcess $process) use (&$commands, $databaseExists, $importError, $compressed, $dump) {
            $command = (string) end($process->command);
            if (str_contains($command, 'DROP DATABASE')) {
                $commands[] = 'drop';

                return 0;
            }
            if (str_contains($command, 'CREATE DATABASE')) {
                $commands[] = 'create';

                return $databaseExists
                    ? Process::result(errorOutput: 'database exists', exitCode: 1)
                    : 0;
            }
            $commands[] = 'import';
            self::assertSame(['bash', '-o', 'pipefail', '-c'], array_slice($process->command, 0, 4));
            self::assertStringStartsWith($compressed ? 'gzip -dc -- ' : 'cat -- ', $process->command[4]);
            self::assertSame($dump, $process->command[6]);

            return Process::result(errorOutput: $importError, exitCode: 1);
        });

        $this->artisan('ops:verify-restore', [
            '--dump' => $dump,
            '--database' => 'rokn_restore_verify_fixture',
            '--confirm' => 'RESTORE_rokn_restore_verify_fixture',
            '--keep' => $keep,
        ])->expectsOutput('Restore drill failed: '.($databaseExists ? 'database exists' : $importError))
            ->assertFailed();

        self::assertSame($expectedCommands, $commands);
        if ($databaseExists) {
            self::assertSame($previousEvidence, $evidence->readSigned('recovery/restore.json'));
        } else {
            self::assertSame(-1, $evidence->readSigned('recovery/restore.json')['pending_migrations']);
        }
    }

    public static function restoreDatabaseOwnershipCases(): array
    {
        return [
            'existing database is rejected' => [true, false, ['create']],
            'failed import cleans up a newly created database' => [false, false, ['create', 'import', 'drop']],
            'keep retains a newly created database for investigation' => [false, true, ['create', 'import']],
            'gzip failure prevents verified evidence' => [false, false, ['create', 'import', 'drop'], true],
        ];
    }

    #[DataProvider('unsupportedTransports')]
    public function test_unsupported_transport_is_rejected_before_any_client_runs(mixed $host, string $socket): void
    {
        config(['database.connections.mysql' => [
            'driver' => 'mysql', 'url' => null, 'host' => $host, 'unix_socket' => $socket,
        ]]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Restore verification requires one explicit TCP host without a Unix socket.');

        $method = new ReflectionMethod(VerifyRestoreDrill::class, 'mysqlConnectionConfig');
        $method->invoke(app(VerifyRestoreDrill::class));
    }

    public static function unsupportedTransports(): array
    {
        return [
            'socket would override the TCP host' => ['restore-host.invalid', '/tmp/mysql.sock'],
            'host list is not one CLI endpoint' => [['first.invalid', 'second.invalid'], ''],
            'localhost can select a PDO Unix socket' => ['localhost', ''],
            'empty host is not an explicit endpoint' => ['', ''],
        ];
    }

    #[DataProvider('databaseIdentities')]
    public function test_actual_pdo_database_identity_must_match_before_migrations(?string $actual, bool $accepted): void
    {
        $connection = $this->createMock(ConnectionInterface::class);
        $connection->expects(self::once())->method('selectOne')
            ->with('SELECT DATABASE() AS database_name')
            ->willReturn((object) ['database_name' => $actual]);
        if (! $accepted) {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Restore connection is not bound to the disposable database.');
        }

        $method = new ReflectionMethod(VerifyRestoreDrill::class, 'assertRestoredDatabase');
        $method->invoke(app(VerifyRestoreDrill::class), $connection, 'rokn_restore_verify_fixture');
    }

    public static function databaseIdentities(): array
    {
        return [
            'disposable database' => ['rokn_restore_verify_fixture', true],
            'production misrouting' => ['production', false],
            'no selected database' => [null, false],
        ];
    }
}
