<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Console\Commands\VerifyRestoreDrill;
use App\Models\AiInputAttachment;
use App\Models\Course;
use App\Models\PortfolioItem;
use App\Models\Project;
use App\Models\ProjectSubmission;
use App\Models\Setting;
use App\Models\User;
use App\Services\BunnyDeliveryService;
use App\Services\BunnyService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use ReflectionMethod;
use Tests\TestCase;

final class RestoreDrillStorageConsistencyTest extends TestCase
{
    use RefreshDatabase;

    public function test_restore_checks_all_attached_project_inputs_and_skips_unattached_uploads(): void
    {
        Http::preventStrayRequests();
        Storage::fake('local');
        $user = $this->learner();
        $course = Course::factory()->make();
        if (Schema::hasColumn('courses', 'tenant_id')) {
            $course->forceFill(['tenant_id' => 1]);
        }
        $course->save();
        $project = Project::factory()->create();
        $primary = "project_submissions/{$user->id}/{$project->id}/primary.txt";
        $secondary = "project_submissions/{$user->id}/{$project->id}/secondary.txt";
        $submission = ProjectSubmission::query()->create([
            'public_id' => (string) Str::uuid(),
            'user_id' => $user->id,
            'project_id' => $project->id,
            'idempotency_key' => (string) Str::uuid(),
            'submission_file' => $primary,
            'submission_metadata' => ['storage_disk' => 'local'],
            'submitted_at' => now(),
        ]);
        Storage::disk('local')->put($primary, 'Primary project deliverable.');
        $this->attachment($user, $course, $primary, $submission);
        $this->attachment($user, $course, $secondary, $submission);
        $this->attachment($user, $course, 'ai_inputs/incomplete-upload.txt', null);

        $connection = DB::connection();
        $command = app(VerifyRestoreDrill::class);
        $sample = new ReflectionMethod(VerifyRestoreDrill::class, 'sampleStoredObjects');
        $arguments = [
            $command, $connection, $connection->getSchemaBuilder(),
            app(BunnyService::class), app(BunnyDeliveryService::class), 20,
        ];
        self::assertSame([3, 1], $sample->invoke(...$arguments));

        Storage::disk('local')->put($secondary, 'Secondary project deliverable.');
        self::assertSame([3, 0], $sample->invoke(...$arguments));
        Http::assertNothingSent();
    }

    public function test_restore_checks_portfolio_images_in_storage_and_videos_in_stream(): void
    {
        config([
            'bunny.library_id' => '8',
            'bunny.stream_api_key' => 'fixture-stream-key',
            'bunny.storage_cdn_hostname' => 'assets.example.test',
            'bunny.storage_token_auth_key' => 'fixture-storage-key',
        ]);
        Setting::query()->create(['bunny_enabled' => true]);
        $portfolio = PortfolioItem::query()->create([
            'user_id' => $this->learner()->id,
            'title' => 'Synthetic portfolio',
        ]);
        $guid = (string) Str::uuid();
        $image = 'portfolios/synthetic-cover.jpg';
        $portfolio->mediaFiles()->create(['file_path' => $image, 'file_type' => 'image']);
        $portfolio->mediaFiles()->create(['file_path' => $guid, 'file_type' => 'video']);

        $videoUrl = "https://video.bunnycdn.com/library/8/videos/{$guid}";
        Http::preventStrayRequests();
        Http::fake([
            "https://assets.example.test/{$image}*" => Http::response('', 206),
            'https://assets.example.test/*' => Http::response('', 404),
            $videoUrl => Http::sequence()->push(['guid' => $guid, 'videoLibraryId' => 8])->push([], 404),
        ]);

        $connection = DB::connection();
        $sample = new ReflectionMethod(VerifyRestoreDrill::class, 'sampleStoredObjects');
        $arguments = [
            app(VerifyRestoreDrill::class), $connection, $connection->getSchemaBuilder(),
            app(BunnyService::class), app(BunnyDeliveryService::class),
        ];
        self::assertSame([2, 0], $sample->invoke(...[...$arguments, 20]));
        self::assertSame([2, 1], $sample->invoke(...[...$arguments, 1]));
        Http::assertNotSent(fn ($request) => str_starts_with($request->url(), "https://assets.example.test/{$guid}"));
    }

    public function test_restore_samples_active_certificates_from_its_own_connection_before_applying_the_limit(): void
    {
        Http::preventStrayRequests();
        Storage::fake('public');
        config([
            'certificate.disk' => 'public',
            'database.connections.restore_certificate_fixture' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
            ],
        ]);
        $connection = DB::connection('restore_certificate_fixture');

        try {
            $schema = $connection->getSchemaBuilder();
            $schema->create('certificates', function (Blueprint $table): void {
                $table->id();
                $table->string('status');
                $table->timestamp('revoked_at')->nullable();
                $table->string('image_path');
            });
            $connection->table('certificates')->insert([
                ['status' => 'active', 'revoked_at' => now(), 'image_path' => 'certificates/revoked-by-date.png'],
                ['status' => 'revoked', 'revoked_at' => null, 'image_path' => 'certificates/revoked-by-status.png'],
                ['status' => 'active', 'revoked_at' => null, 'image_path' => 'certificates/current.png'],
            ]);
            Storage::disk('public')->put('certificates/current.png', 'certificate artifact');
            $sample = new ReflectionMethod(VerifyRestoreDrill::class, 'sampleStoredObjects');
            $arguments = [
                app(VerifyRestoreDrill::class), $connection, $schema,
                app(BunnyService::class), app(BunnyDeliveryService::class), 1,
            ];

            self::assertNotSame($connection, DB::connection());
            self::assertSame([1, 0], $sample->invoke(...$arguments));

            Storage::disk('public')->delete('certificates/current.png');
            self::assertSame([1, 1], $sample->invoke(...$arguments));
            Http::assertNothingSent();
        } finally {
            DB::purge('restore_certificate_fixture');
        }
    }

    private function learner(): User
    {
        return User::query()->forceCreate([
            'name' => 'Restore drill learner',
            'email' => 'restore-drill-learner@example.test',
            'password' => bcrypt('local-fixture-password'),
            'role' => 'client',
            'active' => true,
        ]);
    }

    private function attachment(
        User $user,
        Course $course,
        string $path,
        ?ProjectSubmission $submission,
    ): void {
        AiInputAttachment::query()->create([
            'public_id' => (string) Str::uuid(),
            'client_upload_id' => (string) Str::uuid(),
            'user_id' => $user->id,
            'course_id' => $course->id,
            'owner_type' => $submission === null ? null : AiInputAttachment::OWNER_PROJECT_SUBMISSION,
            'owner_id' => $submission?->id,
            'purpose' => $submission === null
                ? AiInputAttachment::PURPOSE_PROJECT_FOLLOWUP
                : AiInputAttachment::PURPOSE_PROJECT_SUBMISSION,
            'storage_disk' => 'local',
            'storage_path' => $path,
            'original_file_name' => basename($path),
            'mime_type' => 'text/plain',
            'size_bytes' => 20,
            'sha256' => hash('sha256', $path),
            'status' => AiInputAttachment::READY,
        ]);
    }
}
