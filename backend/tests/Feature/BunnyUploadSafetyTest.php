<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\ProbeLessonMedia;
use App\Models\Lesson;
use App\Models\Setting;
use App\Services\BunnyService;
use App\Services\MediaReconciliationService;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Database\Schema\Blueprint;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Tests\Support\FakesBunnyStorage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class BunnyUploadSafetyTest extends TestCase
{
    use FakesBunnyStorage;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('settings', function (Blueprint $table): void {
            $table->id();
            $table->boolean('bunny_enabled')->default(false);
            $table->timestamps();
        });
        Schema::create('courses', function (Blueprint $table): void {
            $table->id();
            $table->string('name_ar')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('lessons', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('list_id')->nullable();
            $table->string('title_ar')->nullable();
            $table->string('title_en')->nullable();
            $table->string('video_source_type')->nullable();
            $table->string('video_link')->nullable();
            $table->string('bunny_video_id')->nullable();
            $table->timestamps();
        });
        Schema::create('lesson_media_states', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('lesson_id')->unique();
            $table->string('provider');
            $table->string('provider_media_id');
            $table->string('status');
            $table->string('protocol')->nullable();
            $table->unsignedInteger('duration_seconds')->nullable();
            $table->json('available_qualities')->nullable();
            $table->json('manifest')->nullable();
            $table->timestamp('last_probe_at')->nullable();
            $table->string('last_error_code')->nullable();
            $table->text('last_error_message')->nullable();
            $table->unsignedSmallInteger('retry_count')->default(0);
            $table->string('integrity_status')->default('unknown');
            $table->json('integrity_issues')->nullable();
            $table->timestamp('last_reconciled_at')->nullable();
            $table->timestamp('quarantined_at')->nullable();
            $table->unsignedBigInteger('probe_generation')->default(0);
            $table->timestamps();
        });
        Schema::create('bunny_video_cleanup_candidates', function (Blueprint $table): void {
            $table->id();
            $table->string('video_guid')->unique();
            $table->unsignedBigInteger('lesson_id')->nullable();
            $table->string('reason');
            $table->timestamp('eligible_after');
            $table->timestamp('reviewed_at')->nullable();
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->timestamp('remote_deleted_at')->nullable();
            $table->text('last_error')->nullable();
            $table->boolean('requires_review')->default(true);
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('last_attempt_at')->nullable();
            $table->timestamps();
        });
        (require database_path('migrations/2026_09_01_000069_create_bunny_video_allocation_intents.php'))->up();
        (require database_path('migrations/2026_09_01_000034_create_bunny_storage_cleanup_candidates.php'))->up();
        (require database_path('migrations/2026_09_01_000051_quarantine_bunny_storage_cleanup.php'))->up();

        config()->set('bunny.stream_api_key', 'test-stream-key');
        config()->set('bunny.library_id', '123');
        Setting::create(['bunny_enabled' => true]);
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('bunny_video_allocation_intents');
        Schema::dropIfExists('bunny_storage_cleanup_candidates');
        Schema::dropIfExists('bunny_video_cleanup_candidates');
        Schema::dropIfExists('lesson_media_states');
        Schema::dropIfExists('lessons');
        Schema::dropIfExists('courses');
        Schema::dropIfExists('settings');
        parent::tearDown();
    }

    public function test_storage_upload_streams_the_file_instead_of_buffering_it(): void
    {
        config()->set('bunny.storage_zone', 'test-zone');
        config()->set('bunny.storage_password', 'test-password');
        config(['bunny.connect_timeout_seconds' => 9, 'bunny.upload_timeout_seconds' => 75]);
        $file = UploadedFile::fake()->createWithContent('lesson.txt', str_repeat('streamed lesson bytes ', 512));
        $streamedFrom = null;
        $sentBytes = null;
        $this->fakeStorageResponses([function (RequestInterface $request, array $options) use (&$streamedFrom, &$sentBytes) {
            self::assertSame('text/plain', $request->getHeaderLine('Content-Type'));
            self::assertSame(9, $options['connect_timeout']);
            self::assertSame(75, $options['timeout']);
            $body = $request->getBody();
            $streamedFrom = $body->getMetadata('uri');
            $sentBytes = (string) $body;

            return new Response(201);
        }]);

        self::assertIsString(app(BunnyService::class)->uploadFileToStorage($file, 'resources'));

        // The provider body reads straight from the uploaded file rather than a
        // second in-memory copy of it.
        self::assertSame(realpath($file->getRealPath()), realpath((string) $streamedFrom));
        self::assertSame(file_get_contents($file->getRealPath()), $sentBytes);
    }

    public function test_replacement_generation_has_its_own_probe_and_stale_job_never_calls_provider(): void
    {
        $courseId = DB::table('courses')->insertGetId([
            'name_ar' => 'كورس',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $lesson = Lesson::query()->create([
            'list_id' => $courseId,
            'title_ar' => 'درس',
            'video_source_type' => 'bunny',
            'bunny_video_id' => 'old-generation',
        ]);
        $oldJob = new ProbeLessonMedia((int) $lesson->id, 'old-generation');
        $lesson->forceFill(['bunny_video_id' => 'new-generation'])->save();
        $newJob = new ProbeLessonMedia((int) $lesson->id, 'new-generation');

        self::assertNotSame($oldJob->uniqueId(), $newJob->uniqueId());
        Http::preventStrayRequests();
        $oldJob->handle(app(MediaReconciliationService::class));
        Http::assertNothingSent();
    }

    public function test_pending_media_probe_releases_its_unique_lock_before_provider_work(): void
    {
        $job = new ProbeLessonMedia(41, 'a3cc17a0-4b61-4e59-a4dc-947eabf36790');

        self::assertInstanceOf(ShouldBeUniqueUntilProcessing::class, $job);
        self::assertSame(
            'lesson-media-probe:41:a3cc17a0-4b61-4e59-a4dc-947eabf36790',
            $job->uniqueId()
        );
    }

    public function test_storage_uploads_use_unique_server_names_and_mime_extensions(): void
    {
        config()->set('bunny.storage_zone', 'test-zone');
        config()->set('bunny.storage_password', 'test-password');
        $urls = [];
        $acceptImage = function (RequestInterface $request) use (&$urls) {
            self::assertSame('image/png', $request->getHeaderLine('Content-Type'));
            $urls[] = (string) $request->getUri();

            return new Response(201);
        };
        $this->fakeStorageResponses([$acceptImage, $acceptImage]);

        $png = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Y9ZQmcAAAAASUVORK5CYII=',
            true
        );
        self::assertIsString($png);
        $service = app(BunnyService::class);
        $first = $service->uploadFileToStorage(
            UploadedFile::fake()->createWithContent('student portrait.png', $png),
            'portfolio'
        );
        $second = $service->uploadFileToStorage(
            UploadedFile::fake()->createWithContent('student portrait.png', $png),
            'portfolio'
        );

        self::assertIsString($first);
        self::assertIsString($second);
        self::assertNotSame($first, $second);
        self::assertMatchesRegularExpression(
            '#^portfolio/[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\\.png$#',
            $first
        );
        self::assertStringNotContainsString('student', $first);
        self::assertStringNotContainsString('portrait', $first);

        self::assertCount(2, $urls);
        self::assertCount(2, array_unique($urls));
    }

    public function test_storage_cleanup_accepts_absent_files_and_retries_provider_failures(): void
    {
        config(['bunny.storage_zone' => 'test-zone', 'bunny.storage_password' => 'test-password']);
        $requests = $this->fakeStorageResponses([new Response(404), new Response(503), new Response(302, ['Location' => 'https://redirect.example.test']), new Response(204)]);
        $storage = app(BunnyService::class);
        foreach ([true, false, false, true] as $expected) {
            self::assertSame($expected, $storage->deleteFileFromStorage('portfolio/work.png'));
        }
        self::assertCount(0, $requests);
    }
}
