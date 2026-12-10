<?php

declare(strict_types=1);

namespace Tests\Feature\API;

use App\Models\BunnyVideoCleanupCandidate;
use App\Models\Course;
use App\Models\PortfolioPublication;
use App\Models\User;
use App\Services\BunnyDeliveryService;
use App\Services\BunnyMediaRegistry;
use App\Services\BunnyService;
use App\Services\PortfolioReviewReadService;
use App\Services\PortfolioShareIdentityService;
use App\Support\RoknPublicUrl;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\CertificateSnapshot;

/**
 * Feature tests covering Portfolio API endpoints:
 * listing user portfolio items, creating new entries, viewing details, and deletion.
 */
class PortfolioEndpointTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DB::table('course_enrollments')->insert([
            'user_id' => $this->user->id,
            'course_id' => $this->courseId,
            'is_active' => true,
        ]);
    }

    public function test_can_list_portfolio_items(): void
    {
        $response = $this->actingAs($this->user, 'api')->getJson('/api/v1/portfolio');
        $this->assertNotEquals(404, $response->status());
    }

    public function test_cursor_continues_past_a_removed_work_without_skipping_the_next_work(): void
    {
        $ownerId = $this->user->id;
        $classmateId = DB::table('users')->insertGetId([
            'name' => 'Synthetic classmate', 'active' => true, 'role' => 'client',
        ]);
        $first = DB::table('portfolio_items')->insertGetId([
            'user_id' => $ownerId, 'title' => 'Featured', 'is_featured' => true, 'sort_order' => 1,
        ]);
        $next = DB::table('portfolio_items')->insertGetId([
            'user_id' => $ownerId, 'title' => 'After seed', 'sort_order' => 10,
        ]);
        $last = DB::table('portfolio_items')->insertGetId([
            'user_id' => $ownerId, 'title' => 'Last', 'sort_order' => 11,
        ]);
        DB::table('portfolio_items')->insert([
            'user_id' => $classmateId, 'title' => 'Private classmate work', 'sort_order' => 1,
        ]);

        $this->actingAs($this->user, 'api');
        $url = '/api/v1/portfolio?summary=1&pagination_mode=cursor&per_page=2';
        $page = $this->getJson($url)->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $first)->assertJsonPath('data.1.id', 1)
            ->assertJsonPath('pagination.has_more_pages', true)
            ->assertJsonPath('pagination.live_project_count', 0);
        $cursor = $page->json('pagination.next_cursor');
        self::assertNotEmpty($cursor);
        DB::table('portfolio_items')->where('id', $first)->delete();

        $this->getJson($url.'&cursor='.rawurlencode($cursor))
            ->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $next)->assertJsonPath('data.1.id', $last)
            ->assertJsonPath('pagination.has_more_pages', false)
            ->assertJsonPath('pagination.next_cursor', null);
        $this->getJson('/api/v1/portfolio?summary=1&page=2&per_page=2')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $last)
            ->assertJsonPath('pagination.total', 3);
    }

    public function test_portfolio_course_covers_are_loaded_in_one_query_for_multiple_courses(): void
    {
        $original = Course::query()->findOrFail($this->courseId);
        DB::table('portfolio_items')->where('id', 1)->update(['course_id' => $original->id]);
        foreach ([1, 2] as $index) {
            $course = $original->replicate();
            $course->save();
            DB::table('portfolio_items')->insert([
                'user_id' => $this->user->id, 'course_id' => $course->id,
                'title' => 'Course project '.$index, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        foreach (['/api/v1/portfolio', '/api/v1/portfolio?summary=1&page=1&per_page=20'] as $endpoint) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            try {
                $this->actingAs($this->user, 'api')->getJson($endpoint)
                    ->assertOk()->assertJsonCount(3, 'data');
                self::assertCount(1, collect(DB::getQueryLog())->filter(
                    fn (array $query): bool => str_contains($query['query'], 'from "photos"')
                ));
            } finally {
                DB::disableQueryLog();
            }
        }
    }

    public function test_portfolio_list_supports_bounded_pages_without_changing_item_contract(): void
    {
        DB::table('portfolio_items')->insert([
            'user_id' => $this->user->id,
            'title' => 'Second item',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($this->user, 'api')
            ->getJson('/api/v1/portfolio?summary=1&page=1&per_page=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('pagination.per_page', 1)
            ->assertJsonPath('pagination.total', 2);
    }

    public function test_can_create_portfolio_item(): void
    {
        $response = $this->actingAs($this->user, 'api')->postJson('/api/v1/portfolio', [
            'title' => 'My Portfolio Item',
            'description' => 'Description here',
            'file_type' => 'text',
            // Client publication flags never bypass the explicit finalize
            // action after at least one media file is durable.
            'is_public' => false,
        ]);
        $response->assertOk()->assertJsonPath('data.is_public', false);
        $this->assertDatabaseHas('portfolio_items', [
            'user_id' => $this->user->id,
            'title' => 'My Portfolio Item',
            'is_public' => false,
        ]);
    }

    public function test_a_retried_create_returns_the_same_item_and_a_changed_retry_conflicts(): void
    {
        $payload = [
            'client_request_id' => '33333333-3333-4333-8333-333333333333',
            'title' => 'Retried project',
            'tools' => ['Figma'],
            'sort_order' => 2,
        ];
        $itemId = $this->actingAs($this->user, 'api')->postJson('/api/v1/portfolio', $payload)
            ->assertOk()
            ->assertJsonPath('replayed', false)
            ->assertJsonPath('data.title', 'Retried project')
            ->assertJsonPath('data.tools', ['Figma'])
            ->json('data.id');
        $count = DB::table('portfolio_items')->count();

        $this->postJson('/api/v1/portfolio', $payload)
            ->assertOk()
            ->assertJsonPath('replayed', true)
            ->assertJsonPath('data.id', $itemId);
        $this->postJson('/api/v1/portfolio', ['title' => 'Different project'] + $payload)
            ->assertStatus(409)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'conflict');

        self::assertSame($count, DB::table('portfolio_items')->count());
        self::assertSame('retried-project', DB::table('portfolio_items')->where('id', $itemId)->value('slug'));
        self::assertSame(0, (int) DB::table('portfolio_items')->where('id', $itemId)->value('is_public'));
    }

    public function test_empty_portfolio_item_cannot_be_published(): void
    {
        $this->actingAs($this->user, 'api')
            ->postJson('/api/v1/portfolio/1/finalize')
            ->assertStatus(409)
            ->assertJsonPath('success', false);

        $this->assertDatabaseHas('portfolio_items', [
            'id' => 1,
            'user_id' => $this->user->id,
            'is_public' => false,
        ]);
    }

    public function test_processing_video_cannot_be_published(): void
    {
        DB::table('portfolio_media')->insert([
            'portfolio_item_id' => 1,
            'file_type' => 'video',
            'file_path' => 'processing-video-guid',
            'sort_order' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $delivery = Mockery::mock(BunnyDeliveryService::class);
        $this->app->instance(BunnyDeliveryService::class, $delivery);
        $bunny = Mockery::mock(BunnyService::class);
        $mediaRegistry = Mockery::mock(BunnyMediaRegistry::class);
        $this->app->instance(BunnyMediaRegistry::class, $mediaRegistry);
        $bunny->shouldReceive('inspectRemoteVideo')->once()->andReturn([
            'state' => 'ok',
            'details' => [
                'status' => 2,
                'encodeProgress' => 50,
                'availableResolutions' => '',
            ],
            'http_status' => 200,
        ]);
        $delivery->shouldNotReceive('videoEmbed');
        $delivery->shouldNotReceive('videoPlayback');
        $this->app->instance(BunnyService::class, $bunny);

        $this->actingAs($this->user, 'api')
            ->postJson('/api/v1/portfolio/1/finalize')
            ->assertStatus(409)
            ->assertJsonPath('success', false);

        $this->assertDatabaseHas('portfolio_items', [
            'id' => 1,
            'is_public' => false,
        ]);
    }

    public function test_ready_media_is_published_only_by_finalize(): void
    {
        DB::table('portfolio_media')->insert([
            'portfolio_item_id' => 1,
            'file_type' => 'image',
            'file_path' => 'portfolio/ready-image.webp',
            'sort_order' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $delivery = Mockery::mock(BunnyDeliveryService::class);
        $this->app->instance(BunnyDeliveryService::class, $delivery);
        $bunny = Mockery::mock(BunnyService::class);
        $mediaRegistry = Mockery::mock(BunnyMediaRegistry::class);
        $this->app->instance(BunnyMediaRegistry::class, $mediaRegistry);
        $delivery->shouldReceive('storageUrl')
            ->twice()
            ->with('portfolio/ready-image.webp', 300)
            ->andReturn('https://cdn.example.test/ready-image');
        $this->app->instance(BunnyService::class, $bunny);

        $this->actingAs($this->user, 'api')
            ->postJson('/api/v1/portfolio/1/finalize')
            ->assertOk()
            ->assertJsonPath('data.is_public', true)
            ->assertJsonPath('data.upload_state', 'ready');

        $this->getJson('/api/v1/portfolio-profile')->assertOk()
            ->assertJsonPath('data.sharing_status', 'pending')
            ->assertJsonPath('data.public_url', null);

        $this->assertDatabaseHas('portfolio_items', [
            'id' => 1,
            'is_public' => true,
            'expected_media_count' => 1,
        ]);
    }

    public function test_appending_new_media_unpublishes_the_previous_share(): void
    {
        DB::table('portfolio_items')->where('id', 1)->update(['is_public' => true]);
        $delivery = Mockery::mock(BunnyDeliveryService::class);
        $this->app->instance(BunnyDeliveryService::class, $delivery);
        $bunny = Mockery::mock(BunnyService::class);
        $mediaRegistry = Mockery::mock(BunnyMediaRegistry::class);
        $this->app->instance(BunnyMediaRegistry::class, $mediaRegistry);
        $upload = UploadedFile::fake()->image('work.jpg', 3200, 1600);
        $sourcePath = $upload->getRealPath();
        $jpeg = file_get_contents($sourcePath);
        // A phone JPEG can store a 90-degree rotation in EXIF.
        $orientation = "Exif\0\0".pack('vvVv', 0x4949, 42, 8, 1)
            .pack('vvVvvV', 0x0112, 3, 1, 6, 0, 0);
        file_put_contents($sourcePath, substr($jpeg, 0, 2)."\xFF\xE1"
            .pack('n', strlen($orientation) + 2).$orientation.substr($jpeg, 2));
        self::assertSame(6, (int) exif_read_data($sourcePath)['Orientation']);
        $sourceHash = hash_file('sha256', $sourcePath);
        $requestId = '33333333-3333-4333-8333-333333333333';
        $stagedPath = null;
        $bunny->shouldReceive('uploadFileToStorage')->once()->with(
            Mockery::on(function (UploadedFile $image) use (&$stagedPath): bool {
                $stagedPath = $image->getRealPath();
                $dimensions = getimagesize($stagedPath);
                self::assertSame('image/webp', $image->getMimeType());
                self::assertSame([1280, 2560], array_slice($dimensions, 0, 2));
                self::assertStringNotContainsString("Exif\0\0", file_get_contents($stagedPath));

                return true;
            }),
            'portfolio', 'portfolio_upload_unpublished'
        )->andReturn('portfolio/new-image.webp');
        $thumbnailPath = null;
        $bunny->shouldReceive('uploadFileToStorage')->once()->with(
            Mockery::on(function (UploadedFile $image) use (&$thumbnailPath): bool {
                $thumbnailPath = $image->getRealPath();
                self::assertSame('image/webp', $image->getMimeType());
                self::assertSame([384, 768], array_slice(getimagesize($thumbnailPath), 0, 2));

                return true;
            }),
            'portfolio', 'portfolio_upload_unpublished'
        )->andReturn('portfolio/new-image-cover.webp');
        $mediaRegistry->shouldReceive('consumeStorageCleanupCandidate')->once()->with('portfolio/new-image.webp');
        $mediaRegistry->shouldReceive('consumeStorageCleanupCandidate')->once()->with('portfolio/new-image-cover.webp');
        $delivery->shouldReceive('storageUrl')
            ->once()
            ->with('portfolio/new-image.webp', 300)
            ->andReturn('https://cdn.example.test/new-image');
        $delivery->shouldReceive('storageUrl')->once()->with('portfolio/new-image-cover.webp', 300)
            ->andReturn('https://cdn.example.test/new-image-cover');
        $this->app->instance(BunnyService::class, $bunny);

        $this->actingAs($this->user, 'api')
            ->post('/api/v1/portfolio/1/media', [
                'client_request_id' => $requestId,
                'file' => $upload,
                'file_type' => 'image',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'ready');

        $this->assertDatabaseHas('portfolio_items', [
            'id' => 1,
            'is_public' => false,
        ]);
        self::assertFileDoesNotExist($stagedPath);
        self::assertFileDoesNotExist($thumbnailPath);
        // The public image's size controls layout. The receipt keeps its input hash.
        $this->assertDatabaseHas('portfolio_media', [
            'portfolio_item_id' => 1,
            'file_path' => 'portfolio/new-image.webp',
            'thumbnail_path' => 'portfolio/new-image-cover.webp',
            'client_request_id' => $requestId,
            'content_sha256' => $sourceHash,
            'width' => 1280,
            'height' => 2560,
        ]);
    }

    public function test_can_view_portfolio_item(): void
    {
        $response = $this->actingAs($this->user, 'api')->getJson('/api/v1/portfolio/1');
        $this->assertNotEquals(404, $response->status());
    }

    public function test_can_delete_portfolio_item(): void
    {
        $response = $this->actingAs($this->user, 'api')->deleteJson('/api/v1/portfolio/1');
        $this->assertNotEquals(404, $response->status());
    }

    public function test_portfolio_mutations_never_cross_account_ownership(): void
    {
        $other = new User;
        $other->name = 'Other Learner';
        $other->phone = '01000000002';
        $other->email = 'other-portfolio@rokn.test';
        $other->password = bcrypt('password123');
        $other->active = true;
        $other->save();

        $this->actingAs($other, 'api')
            ->getJson('/api/v1/portfolio/1')
            ->assertNotFound();
        $this->actingAs($other, 'api')
            ->postJson('/api/v1/portfolio/1', ['title' => 'Taken over'])
            ->assertNotFound();
        $this->actingAs($other, 'api')
            ->postJson('/api/v1/portfolio/1/finalize')
            ->assertNotFound();
        $this->actingAs($other, 'api')
            ->post('/api/v1/portfolio/1/media')
            ->assertNotFound();
        $this->actingAs($other, 'api')
            ->deleteJson('/api/v1/portfolio/1')
            ->assertOk()
            ->assertJsonPath('data.already_deleted', true);

        $this->assertDatabaseHas('portfolio_items', [
            'id' => 1,
            'user_id' => $this->user->id,
            'title' => 'Sample Portfolio Item',
        ]);
    }

    public function test_item_creation_rejects_the_retired_inline_media_contract(): void
    {
        $itemCountBefore = DB::table('portfolio_items')->count();
        $mediaCountBefore = DB::table('portfolio_media')->count();
        $delivery = Mockery::mock(BunnyDeliveryService::class);
        $this->app->instance(BunnyDeliveryService::class, $delivery);
        $bunny = Mockery::mock(BunnyService::class);
        $mediaRegistry = Mockery::mock(BunnyMediaRegistry::class);
        $this->app->instance(BunnyMediaRegistry::class, $mediaRegistry);
        $bunny->shouldNotReceive('uploadFileToStorage');
        $bunny->shouldNotReceive('createVideo');
        $this->app->instance(BunnyService::class, $bunny);

        $response = $this->actingAs($this->user, 'api')->post('/api/v1/portfolio', [
            'title' => 'مشروع قابل لإعادة المحاولة',
            'files' => [UploadedFile::fake()->image('first.jpg', 10, 10)->size(2)],
            'file_types' => ['image'],
        ]);

        $response->assertUnprocessable()->assertJsonValidationErrors(['files', 'file_types']);
        self::assertSame($itemCountBefore, DB::table('portfolio_items')->count());
        self::assertSame($mediaCountBefore, DB::table('portfolio_media')->count());
    }

    public function test_portfolio_creation_rejects_conflicting_idempotency_keys(): void
    {
        $countBefore = DB::table('portfolio_items')->count();

        $this->actingAs($this->user, 'api')
            ->withHeader('Idempotency-Key', '11111111-1111-4111-8111-111111111111')
            ->postJson('/api/v1/portfolio', [
                'client_request_id' => '22222222-2222-4222-8222-222222222222',
                'title' => 'Conflicting request',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('client_request_id');

        self::assertSame($countBefore, DB::table('portfolio_items')->count());
    }

    public function test_video_cannot_bypass_the_resumable_direct_upload_contract(): void
    {
        $delivery = Mockery::mock(BunnyDeliveryService::class);
        $this->app->instance(BunnyDeliveryService::class, $delivery);
        $bunny = Mockery::mock(BunnyService::class);
        $mediaRegistry = Mockery::mock(BunnyMediaRegistry::class);
        $this->app->instance(BunnyMediaRegistry::class, $mediaRegistry);
        $bunny->shouldNotReceive('createVideo');
        $bunny->shouldNotReceive('uploadFileToStorage');
        $this->app->instance(BunnyService::class, $bunny);

        $this->actingAs($this->user, 'api')
            ->post('/api/v1/portfolio/1/media', [
                'file' => UploadedFile::fake()->create('sample.mp4', 10, 'video/mp4'),
                'file_type' => 'video',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['file', 'file_type']);

        self::assertSame(0, DB::table('portfolio_media')->where('file_path', 'orphan-guid')->count());
    }

    public function test_failed_image_append_leaves_no_media_row(): void
    {
        $delivery = Mockery::mock(BunnyDeliveryService::class);
        $this->app->instance(BunnyDeliveryService::class, $delivery);
        $bunny = Mockery::mock(BunnyService::class);
        $mediaRegistry = Mockery::mock(BunnyMediaRegistry::class);
        $this->app->instance(BunnyMediaRegistry::class, $mediaRegistry);
        $bunny->shouldReceive('uploadFileToStorage')
            ->once()
            ->with(
                Mockery::type(UploadedFile::class),
                'portfolio',
                'portfolio_upload_unpublished'
            )
            ->andReturnNull();
        $this->app->instance(BunnyService::class, $bunny);

        $this->actingAs($this->user, 'api')
            ->post('/api/v1/portfolio/1/media', [
                'file' => UploadedFile::fake()->image('work.jpg', 10, 10)->size(2),
                'file_type' => 'image',
            ])
            ->assertStatus(503)
            ->assertJsonPath('success', false);

        self::assertSame(0, DB::table('portfolio_media')->where('portfolio_item_id', 1)->count());
    }

    public function test_remote_cleanup_failure_keeps_portfolio_metadata_retryable(): void
    {
        DB::table('portfolio_items')->where('id', 1)->update([
            'is_public' => true,
            'expected_media_count' => 0,
        ]);
        $mediaId = (int) DB::table('portfolio_media')->insertGetId([
            'portfolio_item_id' => 1,
            'file_type' => 'video',
            'file_path' => 'remote-guid',
            'sort_order' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $delivery = Mockery::mock(BunnyDeliveryService::class);
        $this->app->instance(BunnyDeliveryService::class, $delivery);
        $bunny = Mockery::mock(BunnyService::class);
        $mediaRegistry = Mockery::mock(BunnyMediaRegistry::class);
        $this->app->instance(BunnyMediaRegistry::class, $mediaRegistry);
        $mediaRegistry->shouldReceive('queueVideoCleanup')
            ->once()
            ->with('remote-guid', null, 'portfolio_media_deleted', 1, false)
            ->andReturn(new BunnyVideoCleanupCandidate(['video_guid' => 'remote-guid']));
        $this->app->instance(BunnyService::class, $bunny);

        $this->actingAs($this->user, 'api')
            ->deleteJson("/api/v1/portfolio/1/media/{$mediaId}")
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertDatabaseMissing('portfolio_media', ['id' => $mediaId]);
        $this->assertDatabaseHas('portfolio_items', [
            'id' => 1,
            'is_public' => false,
        ]);
    }

    public function test_portfolio_contract_never_exposes_private_storage_identifiers(): void
    {
        DB::table('portfolio_media')->insert([
            'portfolio_item_id' => 1,
            'file_type' => 'image',
            'file_path' => 'portfolio/private-object.jpg',
            'thumbnail_path' => 'portfolio/private-thumbnail.jpg',
            'sort_order' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $delivery = Mockery::mock(BunnyDeliveryService::class);
        $this->app->instance(BunnyDeliveryService::class, $delivery);
        $bunny = Mockery::mock(BunnyService::class);
        $mediaRegistry = Mockery::mock(BunnyMediaRegistry::class);
        $this->app->instance(BunnyMediaRegistry::class, $mediaRegistry);
        $delivery->shouldReceive('storageUrl')
            ->once()
            ->with('portfolio/private-object.jpg', 300)
            ->andReturn('https://cdn.example/signed-image');
        $delivery->shouldReceive('storageUrl')->once()->with('portfolio/private-thumbnail.jpg', 300)
            ->andReturn('https://cdn.example/signed-cover');
        $this->app->instance(BunnyService::class, $bunny);

        $this->actingAs($this->user, 'api')
            ->getJson('/api/v1/portfolio')
            ->assertOk()
            ->assertJsonPath('data.0.media.0.thumbnail_url', 'https://cdn.example/signed-cover')
            ->assertJsonPath('data.0.media.0.image_url', 'https://cdn.example/signed-image')
            ->assertJsonMissingPath('data.0.media.0.file_path')
            ->assertJsonMissingPath('data.0.media.0.thumbnail_path');
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_public_share_contains_only_public_portfolio_identity_and_works(bool $existingLink): void
    {
        $identity = app(PortfolioShareIdentityService::class);
        if ($existingLink) {
            $this->user->forceFill(['portfolio_slug' => 'rokn-aaaaaaaaaaaaaaaaaaaaaaaa'])->save();
        }
        $slug = $identity->ensure($this->user);
        if ($existingLink) {
            self::assertSame('rokn-aaaaaaaaaaaaaaaaaaaaaaaa', $slug);
        } else {
            self::assertMatchesRegularExpression('/^rokn-[a-f0-9]{32}$/', $slug);
        }
        self::assertSame($slug, $identity->ensure($this->user->fresh()));
        $mediaPublicId = (string) Str::uuid();
        $certificatePublicId = (string) Str::uuid();
        $this->user->forceFill([
            'portfolio_slug' => $slug,
            'portfolio_headline' => null,
            'job_title' => 'وظيفة الحساب الخاصة',
            'bio' => 'نبذة الحساب الخاصة',
        ])->save();
        DB::table('portfolio_items')->where('id', 1)->update([
            'is_public' => true,
            'expected_media_count' => 1,
        ]);
        DB::table('portfolio_media')->insert([
            'portfolio_item_id' => 1,
            'public_id' => $mediaPublicId,
            'file_type' => 'image',
            'file_path' => 'portfolio/public-work.webp',
            'sort_order' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Storage::fake('public');
        Storage::disk('public')->put('certificates/private.png', 'certificate');
        DB::table('certificates')->insert([
            'public_id' => $certificatePublicId,
            'user_id' => $this->user->id,
            'course_id' => $this->courseId,
            'holder_name' => 'اسم حامل الشهادة',
            'course_name' => 'شهادة لا تخص رابط الأعمال',
            'certificate_text_template_key' => 'completion',
            ...CertificateSnapshot::database($certificatePublicId),
            'image_path' => 'certificates/private.png',
            'status' => 'active',
            'verification_level' => 'completion',
            'generated_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $delivery = Mockery::mock(BunnyDeliveryService::class);
        $this->app->instance(BunnyDeliveryService::class, $delivery);
        $bunny = Mockery::mock(BunnyService::class);
        $mediaRegistry = Mockery::mock(BunnyMediaRegistry::class);
        $this->app->instance(BunnyMediaRegistry::class, $mediaRegistry);
        $delivery->shouldReceive('storageUrl')
            ->once()
            // Approved public media: short grace past a one-hour signing bucket.
            ->with('portfolio/public-work.webp', 600, 3600)
            ->andReturn('https://cdn.example.test/public-work');
        $this->app->instance(BunnyService::class, $bunny);

        $owner = $this->user->fresh();
        $snapshot = app(PortfolioReviewReadService::class)->snapshot($owner);
        $owner->forceFill(['portfolio_sharing_status' => 'approved', 'portfolio_approved_hash' => $snapshot['hash']])->save();
        PortfolioPublication::query()->updateOrCreate(['user_id' => $owner->id], [
            'revision' => $snapshot['revision'], 'content_hash' => $snapshot['hash'],
            'content' => json_encode($snapshot['content'], JSON_THROW_ON_ERROR),
            'published_at' => now(),
        ]);
        $deliveryUrl = RoknPublicUrl::portfolioMedia($slug, $mediaPublicId).'?'.http_build_query([
            'revision' => $snapshot['revision'], 'snapshot' => $snapshot['hash'],
        ]);
        $response = $this->getJson("/api/v1/public/portfolios/{$slug}");
        $response
            ->assertOk()
            ->assertJsonPath('data.profile.name', 'API Test User')
            ->assertJsonPath('data.profile.headline', null)
            ->assertJsonPath(
                'data.projects.0.media.0.image_url',
                $deliveryUrl
            )
            ->assertJsonMissingPath('data.profile.bio')
            ->assertJsonMissingPath('data.profile.is_public')
            ->assertJsonMissingPath('data.certificates')
            ->assertJsonMissingPath('data.highlighted_certificate')
            ->assertJsonMissingPath('data.badges')
            ->assertJsonMissingPath('data.projects.0.id')
            ->assertJsonMissingPath('data.projects.0.slug')
            ->assertJsonMissingPath('data.projects.0.source_project_id')
            ->assertJsonMissingPath('data.projects.0.upload_state')
            ->assertJsonMissingPath('data.projects.0.expected_media_count')
            ->assertJsonMissingPath('data.projects.0.media.0.id')
            ->assertJsonMissingPath('data.projects.0.media.0.public_id')
            ->assertJsonMissingPath('data.projects.0.media.0.status');

        $this->get("/@{$slug}")
            ->assertOk()
            ->assertSee('Sample Portfolio Item')
            ->assertDontSee('وظيفة الحساب الخاصة')
            ->assertDontSee('نبذة الحساب الخاصة')
            ->assertDontSee('شهادة لا تخص رابط الأعمال')
            ->assertDontSee('الشارات المهنية');

        $mediaResponse = $this->get($deliveryUrl);
        $mediaResponse->assertRedirect('https://cdn.example.test/public-work');
        self::assertTrue($mediaResponse->headers->hasCacheControlDirective('no-store'));
        self::assertFalse($mediaResponse->headers->hasCacheControlDirective('public'));
        self::assertEmpty($mediaResponse->headers->getCookies());

        DB::table('portfolio_items')->where('id', 1)->update(['hidden_at' => now()]);
        $this->get($deliveryUrl)->assertNotFound();
    }
}
