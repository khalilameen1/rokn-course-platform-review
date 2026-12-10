<?php

declare(strict_types=1);

namespace Tests\Feature\API;

use App\Jobs\RecoverPendingCertificate;
use App\Services\CertificateService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Support\CertificateSnapshot;

/**
 * GET /certificates/{course} only reads (RFC 9110 safe method). A pending
 * artifact is re-queued by the issue POST and by the scheduled
 * certificates:recover-pending command.
 */
final class CertificateReadWritePathTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        DB::table('course_enrollments')->insert([
            'user_id' => $this->user->id, 'course_id' => $this->courseId, 'is_active' => true,
        ]);
    }

    public function test_polling_a_pending_certificate_neither_writes_nor_queues_work(): void
    {
        $publicId = $this->pendingCertificate(now());

        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            $queries[] = $query->sql;
        });
        foreach ([1, 2] as $poll) {
            $this->actingAs($this->user, 'api')
                ->getJson("/api/v1/certificates/{$this->courseId}")
                ->assertStatus(202)
                ->assertJsonPath('code', 'certificate_generating')
                ->assertJsonPath('data.can_retry', false)
                ->assertJsonPath('data.public_id', $publicId)
                ->assertJsonPath('data.certificate.public_id', $publicId)
                ->assertJsonPath('data.certificate.status', 'pending')
                ->assertJsonPath('data.certificate.certificate_url', '')
                ->assertHeader('Retry-After', '3')
                ->assertJsonPath('data.status_endpoint', "/api/v1/certificates/{$this->courseId}");
        }

        self::assertSame([], array_values(array_filter(
            $queries,
            fn (string $sql): bool => preg_match('/^\s*(insert|update|delete|replace)\b/i', $sql) === 1
        )));
        Queue::assertNotPushed(RecoverPendingCertificate::class);
    }

    public function test_inventory_uses_recorded_artifacts_without_storage_and_status_checks_live_availability(): void
    {
        $publicId = $this->pendingCertificate(now());
        DB::table('certificates')->where('public_id', $publicId)->update(['image_path' => 'certificates/missing.png']);
        $this->actingAs($this->user, 'api');

        Storage::shouldReceive('disk')->once()->andReturn(
            new class
            {
                public function exists(string $path): bool
                {
                    return false;
                }
            }
        );
        $this->getJson('/api/v1/certificates?shelf=1')->assertOk()
            ->assertJsonPath('data.0.status', 'active');
        $this->getJson("/api/v1/certificates/{$this->courseId}")->assertAccepted()
            ->assertJsonPath('data.certificate.status', 'pending');
        Queue::assertNotPushed(RecoverPendingCertificate::class);
    }

    public function test_the_issue_post_requeues_a_pending_certificate(): void
    {
        $this->pendingCertificate(now());

        $this->actingAs($this->user, 'api')
            ->postJson("/api/v1/certificates/{$this->courseId}/issue", ['holder_name' => 'طالب الاختبار'])
            ->assertStatus(202)
            ->assertJsonPath('code', 'certificate_generating');

        Queue::assertPushed(RecoverPendingCertificate::class, 1);
    }

    public function test_the_scheduled_recovery_requeues_a_stale_pending_certificate(): void
    {
        $this->pendingCertificate(now()->subMinutes(10));

        $this->actingAs($this->user, 'api')->getJson('/api/v1/certificates')
            ->assertOk()->assertJsonPath('data.0.can_retry', true);

        $this->artisan('certificates:recover-pending', ['--limit' => 10])->assertSuccessful();

        Queue::assertPushed(RecoverPendingCertificate::class, 1);
    }

    public function test_a_failed_render_reports_its_next_retry_and_does_not_enqueue_before_it_is_due(): void
    {
        $this->freezeTime(function (): void {
            $publicId = $this->pendingCertificate(now()->subMinutes(10));
            $certificateId = (int) DB::table('certificates')->where('public_id', $publicId)->value('id');
            (new RecoverPendingCertificate($certificateId))->failed(new RuntimeException('Test storage unavailable'));
            $retryAt = now()->addMinutes(30)->toIso8601String();
            $endpoint = "/api/v1/certificates/{$this->courseId}";
            $this->actingAs($this->user, 'api');

            $this->getJson('/api/v1/certificates')->assertOk()
                ->assertJsonPath('data.0.status', 'pending')
                ->assertJsonPath('data.0.retry_scheduled_at', $retryAt)
                ->assertJsonPath('data.0.can_retry', false);
            $this->getJson($endpoint)->assertAccepted()
                ->assertJsonPath('data.retry_scheduled_at', $retryAt)
                ->assertHeader('Retry-After', '1800');
            $this->postJson($endpoint.'/issue')->assertAccepted()
                ->assertJsonPath('data.retry_scheduled_at', $retryAt)
                ->assertHeader('Retry-After', '1800');
            Queue::assertNotPushed(RecoverPendingCertificate::class);

            $this->travel(30)->minutes();
            $this->postJson($endpoint.'/issue')->assertAccepted()
                ->assertJsonPath('data.retry_scheduled_at', $retryAt)
                ->assertHeader('Retry-After', '30');
            Queue::assertPushed(RecoverPendingCertificate::class, 1);
            self::assertSame(1, DB::table('certificates')->where('user_id', $this->user->id)->count());
        });
    }

    public function test_terminal_artifact_failure_is_unavailable_without_enqueuing_or_rewriting_the_receipt(): void
    {
        $publicId = $this->pendingCertificate(now()->subMinutes(10));
        $endpoint = "/api/v1/certificates/{$this->courseId}";
        $this->actingAs($this->user, 'api');
        foreach (['subject_missing', 'snapshot_invalid'] as $code) {
            Queue::fake();
            DB::table('certificates')->where('public_id', $publicId)->update([
                'recovery_failure_code' => $code,
                'recovery_failed_at' => now(),
                'recovery_attempts' => 3,
                'recovery_next_attempt_at' => null,
            ]);
            $before = DB::table('certificates')->where('public_id', $publicId)->first();
            $this->getJson($endpoint)->assertConflict()
                ->assertJsonPath('code', 'certificate_recovery_unavailable');
            $this->postJson($endpoint.'/issue')->assertConflict()
                ->assertJsonPath('code', 'certificate_recovery_unavailable');
            $this->getJson('/api/v1/certificates')->assertOk()
                ->assertJsonPath('data', [])
                ->assertJsonPath('unavailable_course_ids', [$this->courseId]);
            $this->artisan('certificates:recover-pending')->assertSuccessful();
            Queue::assertNotPushed(RecoverPendingCertificate::class);

            $renderer = \Mockery::mock(CertificateService::class);
            $renderer->shouldNotReceive('generate');
            $job = new RecoverPendingCertificate((int) $before->id);
            $job->handle($renderer);
            // A late failed job cannot replace a permanent reason with a
            // transient retry date and re-enable an already retired artifact.
            $job->failed(new RuntimeException('late storage failure'));
            self::assertEquals($before, DB::table('certificates')->where('id', $before->id)->first());
        }
    }

    private function pendingCertificate(mixed $updatedAt): string
    {
        $publicId = (string) Str::uuid();
        DB::table('certificates')->insert([
            'public_id' => $publicId,
            'user_id' => $this->user->id,
            'course_id' => $this->courseId,
            'holder_name' => 'طالب الاختبار',
            'course_name' => 'دورة تجريبية',
            'certificate_text_template_key' => 'completion',
            ...CertificateSnapshot::database($publicId),
            'image_path' => 'pending',
            'status' => 'active',
            'generated_at' => now(),
            'created_at' => $updatedAt,
            'updated_at' => $updatedAt,
        ]);

        return $publicId;
    }
}
