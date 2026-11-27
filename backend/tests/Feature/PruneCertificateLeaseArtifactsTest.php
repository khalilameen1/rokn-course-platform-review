<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Certificate;
use App\Models\Course;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class PruneCertificateLeaseArtifactsTest extends TestCase
{
    use RefreshDatabase;

    public function test_cleanup_reaches_abandoned_images_past_a_batch_of_retained_files(): void
    {
        config(['certificate.disk' => 'public']);
        $disk = Storage::fake('public');
        $user = User::query()->forceCreate([
            'name' => 'Certificate cleanup learner', 'email' => 'certificate-cleanup@rokn.test', 'role' => 'client', 'active' => true,
        ]);
        $course = Course::factory()->create(Schema::hasColumn('courses', 'tenant_id') ? ['tenant_id' => 1] : []);
        $publicId = '00000000-0000-4000-8000-000000000001';
        $retainedImage = "certificates/certificate_{$publicId}_00000000000000000000000000000000.png";
        $legacyImage = "certificates/certificate_{$publicId}.png";
        $abandonedImage = "certificates/certificate_{$publicId}_ffffffffffffffffffffffffffffffff.png";
        $certificate = Certificate::query()->create([
            'public_id' => $publicId, 'user_id' => $user->id, 'course_id' => $course->id,
            'holder_name' => $user->name, 'course_name' => $course->name_ar,
            'generated_at' => now()->subDays(2), 'image_path' => $retainedImage,
            'status' => 'active', 'verification_level' => 'completion',
        ]);

        $old = now()->subDays(2)->timestamp;
        foreach ([$retainedImage, $legacyImage, $abandonedImage] as $path) {
            $disk->put($path, 'old image');
            touch($disk->path($path), $old);
        }
        $retainedPaths = [$retainedImage, $legacyImage];
        for ($index = 1; $index <= 98; $index++) {
            $path = sprintf('certificates/certificate_%s_%032x.png', $publicId, $index);
            $disk->put($path, 'recent lease image');
            $retainedPaths[] = $path;
        }

        $this->artisan('data:prune-operational', ['--limit' => 100, '--max-seconds' => 0])->assertSuccessful();

        $disk->assertExists($retainedPaths)->assertMissing($abandonedImage);
        self::assertSame($retainedImage, $certificate->fresh()->image_path);
    }
}
