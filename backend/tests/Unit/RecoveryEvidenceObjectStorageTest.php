<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\RecoveryEvidenceService;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class RecoveryEvidenceObjectStorageTest extends TestCase
{
    public function test_backup_verifier_does_not_sign_a_dump_when_gzip_reports_corruption(): void
    {
        $artifact = storage_path('truncated.sql.gz');
        File::put($artifact, substr(gzencode(str_repeat('SELECT 1;'.PHP_EOL, 12)), 0, -8));
        Storage::fake('local');
        config([
            'operations.recovery_evidence_disk' => 'local',
            'operations.recovery_evidence_signing_key' => str_repeat('k', 48),
            'operations.backup_evidence_path' => 'recovery/latest-backup.json',
        ]);
        Process::preventStrayProcesses();
        Process::fake(static function (PendingProcess $process) use ($artifact) {
            self::assertSame(['gzip', '--test', '--', $artifact], $process->command);

            return Process::result(errorOutput: 'gzip: unexpected end of file', exitCode: 1);
        });

        $this->artisan('ops:verify-backup', [
            '--artifact' => $artifact,
            '--provider' => 'fixture',
            '--snapshot-at' => now()->utc()->toIso8601String(),
        ])->expectsOutput('Backup verification failed: Compressed artifact failed gzip integrity verification.')
            ->assertFailed();
        Storage::disk('local')->assertMissing('recovery/latest-backup.json');
    }

    public function test_signed_evidence_round_trips_through_a_private_shared_disk(): void
    {
        Storage::fake('s3');
        config([
            'operations.recovery_evidence_disk' => 's3',
            'operations.recovery_evidence_signing_key' => str_repeat('k', 48),
        ]);

        $path = 'recovery/latest-backup.json';
        $payload = [
            'snapshot_at' => now()->utc()->toIso8601String(),
            'marker_generation' => 'generation-1',
            'rpo_seconds' => 30,
        ];

        $evidence = app(RecoveryEvidenceService::class);
        $evidence->write($path, $payload);

        Storage::disk('s3')->assertExists($path);
        self::assertSame($payload, $evidence->readSigned($path));

        $tampered = json_decode((string) Storage::disk('s3')->get($path), true, 64, JSON_THROW_ON_ERROR);
        $tampered['rpo_seconds'] = 999;
        Storage::disk('s3')->put($path, json_encode($tampered, JSON_THROW_ON_ERROR));

        self::assertNull($evidence->readSigned($path));
    }
}
