<?php

declare(strict_types=1);

namespace Tests\Feature\API;

use App\Models\Course;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\CertificateSnapshot;

/**
 * Feature tests covering Certificate API endpoints:
 * listing user earned certificates and retrieving specific course certificates.
 */
class CertificateEndpointTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        config()->set('certificate.disk', 'public');
        Storage::disk('public')->put('certificates/test-certificate.png', 'certificate');
    }

    public function test_can_list_certificates(): void
    {
        $this->grantCourseAccess();
        $publicId = (string) Str::uuid();
        DB::table('certificates')->insert([
            'public_id' => $publicId,
            'user_id' => $this->user->id,
            'course_id' => $this->courseId,
            'holder_name' => 'طالب الاختبار',
            'course_name' => 'دورة تجريبية',
            'certificate_text_template_key' => 'completion',
            ...CertificateSnapshot::database($publicId),
            'image_path' => 'certificates/test-certificate.png',
            'status' => 'active',
            'generated_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $otherUser = User::query()->create([
            'name' => 'Other Student',
            'email' => 'certificate-owner@example.test',
            'phone' => '01000000009',
            'password' => bcrypt('password'),
            'active' => true,
        ]);
        $otherPublicId = (string) Str::uuid();
        DB::table('certificates')->insert([
            'public_id' => $otherPublicId,
            'user_id' => $otherUser->id,
            'course_id' => $this->courseId,
            'holder_name' => 'طالب آخر',
            'course_name' => 'دورة تجريبية',
            'certificate_text_template_key' => 'completion',
            ...CertificateSnapshot::database($otherPublicId),
            'image_path' => 'certificates/private.png',
            'status' => 'active',
            'generated_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($this->user, 'api')
            ->getJson('/api/v1/certificates')
            ->assertOk()
            ->assertJsonPath('status', 200)
            ->assertJsonPath('success', true)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.public_id', $publicId)
            ->assertJsonPath('data.0.status', 'active')
            ->assertJsonPath('data.0.course_id', $this->courseId)
            ->assertJsonMissingPath('data.0.id')
            ->assertJsonMissingPath('data.0.certificate_id')
            ->assertJsonMissingPath('data.0.course')
            ->assertJsonMissingPath('data.0.download_url')
            ->assertJsonMissingPath('data.0.portfolio_url')
            ->assertJsonMissingPath('data.0.share_url')
            ->assertJsonStructure([
                'data' => [[
                    'public_id', 'course_id', 'certificate_url',
                    'certificate_pdf_url', 'verification_url',
                    'status', 'verification_level',
                    'generated_at',
                ]],
            ]);
    }

    public function test_certificate_view_can_find_earned_credential_after_access_expires(): void
    {
        $this->grantCourseAccess();
        DB::table('course_enrollments')->where('user_id', $this->user->id)->update([
            'completed_curriculum_revision' => 1,
            'completed_with_projects' => true,
            'curriculum_completed_at' => now()->subDays(2),
            'expires_at' => now()->subDay(),
        ]);

        $this->actingAs($this->user, 'api');
        $this->getJson('/api/v1/learning/courses')->assertOk()->assertJsonCount(0, 'data.items');
        $earned = '/api/v1/learning/courses?include_earned_certificates=1';
        foreach ([$earned, $earned.'&course_id='.$this->courseId] as $request) {
            $this->getJson($request)
                ->assertOk()->assertJsonPath('data.items.0.course_id', $this->courseId)
                ->assertJsonPath('data.items.0.certificate_available', true)
                ->assertJsonPath('data.items.0.resume.available', false);
        }
    }

    public function test_incomplete_legacy_certificate_does_not_block_another_certificate(): void
    {
        $legacyCourse = Course::query()->findOrFail($this->courseId)->replicate();
        $legacyCourse->forceFill(['name_ar' => 'كورس قديم'])->save();
        $publicId = (string) Str::uuid();
        $valid = [
            'user_id' => $this->user->id,
            'public_id' => $publicId,
            'course_id' => $this->courseId,
            'holder_name' => 'طالب الاختبار',
            'course_name' => 'دورة تجريبية',
            'certificate_text_template_key' => 'completion',
            ...CertificateSnapshot::database($publicId),
            'image_path' => 'certificates/test-certificate.png',
            'status' => 'active',
            'generated_at' => now()->subDay(),
        ];
        $legacyPublicId = (string) Str::uuid();
        DB::table('certificates')->insert([
            $valid,
            array_replace($valid, [
                'public_id' => $legacyPublicId,
                ...CertificateSnapshot::database($legacyPublicId),
                'course_id' => (int) $legacyCourse->id,
                'holder_name' => null,
                'generated_at' => now(),
            ]),
        ]);

        $this->actingAs($this->user, 'api');
        $this->getJson('/api/v1/certificates')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.public_id', $valid['public_id'])
            ->assertJsonPath('data.0.status', 'active')
            ->assertJsonPath('unavailable_course_ids', [(int) $legacyCourse->id]);

        $this->getJson("/api/v1/certificates?course_id={$this->courseId}")->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.public_id', $valid['public_id'])
            ->assertJsonPath('unavailable_course_ids', []);
        $this->getJson("/api/v1/certificates?course_id={$legacyCourse->id}")->assertOk()
            ->assertJsonPath('data', [])
            ->assertJsonPath('unavailable_course_ids', [(int) $legacyCourse->id]);
        $this->getJson('/api/v1/certificates?course_id=0')->assertUnprocessable();

        $this->getJson("/api/v1/certificates/{$legacyCourse->id}")->assertConflict()
            ->assertJsonPath('code', 'certificate_snapshot_invalid');
        $this->postJson("/api/v1/certificates/{$legacyCourse->id}/issue", ['holder_name' => 'طالب ركن'])
            ->assertConflict()->assertJsonPath('code', 'certificate_snapshot_invalid');
        self::assertSame(2, DB::table('certificates')->where('user_id', $this->user->id)->count());
    }

    public function test_can_view_course_certificate(): void
    {
        $this->grantCourseAccess();
        $publicId = (string) Str::uuid();
        DB::table('certificates')->insert([
            'public_id' => $publicId,
            'user_id' => $this->user->id,
            'course_id' => $this->courseId,
            'holder_name' => 'طالب الاختبار',
            'course_name' => 'دورة تجريبية',
            'certificate_text_template_key' => 'completion',
            ...CertificateSnapshot::database($publicId),
            'image_path' => 'certificates/test-certificate.png',
            'status' => 'active',
            'generated_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($this->user, 'api')
            ->getJson("/api/v1/certificates/{$this->courseId}")
            ->assertOk()
            ->assertJsonPath('data.public_id', $publicId)
            ->assertJsonPath('data.course_id', $this->courseId);
    }

    public function test_revoked_certificate_remains_in_owner_list_to_prevent_reissue(): void
    {
        $this->grantCourseAccess();
        $publicId = (string) Str::uuid();
        DB::table('certificates')->insert([
            'public_id' => $publicId,
            'user_id' => $this->user->id,
            'course_id' => $this->courseId,
            'holder_name' => 'طالب الاختبار',
            'course_name' => 'دورة تجريبية',
            'certificate_text_template_key' => 'completion',
            ...CertificateSnapshot::database($publicId),
            'image_path' => 'certificates/test-certificate.png',
            // Either marker is terminal. This deliberately models a process
            // interrupted between recording the timestamp and status update.
            'status' => 'active',
            'revoked_at' => now(),
            'generated_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($this->user, 'api')
            ->getJson('/api/v1/certificates')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.public_id', $publicId)
            ->assertJsonPath('data.0.status', 'revoked')
            ->assertJsonPath('data.0.certificate_url', '');

        $this->actingAs($this->user, 'api')
            ->getJson("/api/v1/certificates/{$this->courseId}")
            ->assertGone()
            ->assertJsonPath('code', 'certificate_revoked');
    }

    public function test_certificate_endpoints_require_authentication(): void
    {
        $this->getJson('/api/v1/certificates')->assertUnauthorized();
        $this->getJson("/api/v1/certificates/{$this->courseId}")->assertUnauthorized();
    }

    private function grantCourseAccess(): void
    {
        DB::table('course_enrollments')->insert([
            'user_id' => $this->user->id,
            'course_id' => $this->courseId,
            'is_active' => true,
            'enrolled_at' => now(),
            'access_granted_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
