<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\BunnyStorageCleanupCandidate;
use App\Models\Course;
use App\Models\CourseEnrollment;
use App\Models\PortfolioItem;
use App\Models\PortfolioMedia;
use App\Models\Project;
use App\Models\User;
use App\Services\BunnyDeliveryService;
use App\Services\BunnyMediaRegistry;
use App\Services\BunnyService;
use App\Services\CertificateQrDestinationService;
use App\Services\PortfolioModerationService;
use App\Services\PortfolioReviewReadService;
use App\Services\PublicPortfolioService;
use App\Support\RoknPublicUrl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Draft/published portfolio, share previews and project pages: the learner's own work, without course labels or contact links. */
final class PortfolioPublicationTest extends TestCase
{
    use RefreshDatabase;

    public function test_reading_share_link_does_not_load_project_or_media_models(): void
    {
        $owner = $this->owner();
        $this->work($owner, 'Published project');
        $this->approve($owner);
        $reads = 0;
        $count = static function () use (&$reads): void {
            $reads++;
        };
        PortfolioItem::retrieved($count);
        PortfolioMedia::retrieved($count);
        self::assertSame(RoknPublicUrl::portfolio($owner->portfolio_slug), $owner->profile_deeplink);
        self::assertSame(0, $reads);
        DB::table('portfolio_publications')->where('user_id', $owner->id)->update(['content' => '{']);
        self::assertNull($owner->profile_deeplink);
    }

    public function test_portfolio_page_keeps_sharing_availability_when_live_work_is_on_a_later_page(): void
    {
        $owner = $this->owner();
        $approved = $this->work($owner, 'Approved work');
        $this->approve($owner);
        $draft = $owner->portfolioItems()->create([
            'title' => 'Pinned draft', 'is_featured' => true, 'is_public' => false,
        ]);
        $this->actingAs($owner->fresh(), 'api');
        $url = '/api/v1/portfolio?summary=1&pagination_mode=cursor&per_page=1';

        $first = $this->getJson($url)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $draft->id)
            ->assertJsonPath('data.0.is_live', false)
            ->assertJsonPath('pagination.live_project_count', 1);
        $this->getJson($url.'&cursor='.rawurlencode($first->json('pagination.next_cursor')))
            ->assertOk()->assertJsonPath('data.0.id', $approved->id)
            ->assertJsonPath('data.0.is_live', true);
    }

    public function test_large_image_upload_stores_a_small_cover_and_removes_both_when_deleted(): void
    {
        $owner = $this->owner();
        $this->enrollPortfolioOwner($owner);
        $item = $owner->portfolioItems()->create(['title' => 'Uploaded work']);
        $sizes = [];
        $paths = ['portfolio/work.webp', 'portfolio/cover.webp'];
        $this->mock(BunnyService::class)->shouldReceive('uploadFileToStorage')->twice()
            ->andReturnUsing(function ($file) use (&$sizes, &$paths) {
                $sizes[] = array_slice(getimagesize($file->getRealPath()), 0, 2);
                $path = array_shift($paths);
                app(BunnyMediaRegistry::class)->queueStorageCleanup($path, 'portfolio_upload_unpublished');
                return $path;
            });
        $delivery = $this->mock(BunnyDeliveryService::class);
        $delivery->shouldReceive('storageUrl')->andReturnUsing(fn ($path) => 'https://cdn.example/'.$path);
        $response = $this->actingAs($owner, 'api')->post("/api/v1/portfolio/{$item->id}/media", [
            'file' => \Illuminate\Http\UploadedFile::fake()->image('project.jpg', 1080, 1920),
            'file_type' => 'image', 'client_request_id' => (string) Str::uuid(),
        ], ['Accept' => 'application/json'])->assertOk();
        self::assertSame([[1080, 1920], [432, 768]], $sizes);
        $response->assertJsonPath('data.image_url', 'https://cdn.example/portfolio/work.webp')
            ->assertJsonPath('data.thumbnail_url', 'https://cdn.example/portfolio/cover.webp');
        $this->deleteJson("/api/v1/portfolio/{$item->id}/media/".$response->json('data.id'))->assertOk();
        foreach (['portfolio/work.webp', 'portfolio/cover.webp'] as $path) {
            $this->assertDatabaseHas('bunny_storage_cleanup_candidates', ['path_hash' => hash('sha256', $path)]);
        }
    }

    public function test_finalize_keeps_the_stream_dimensions_for_publication(): void
    {
        $owner = $this->owner();
        $item = $this->work($owner, 'Portrait', ['file_type' => 'video', 'file_path' => (string) Str::uuid()]);
        $this->mock(BunnyService::class)->shouldReceive('inspectRemoteVideo')->once()->andReturn([
            'state' => 'ok', 'details' => ['status' => 4, 'width' => 720, 'height' => 1280, 'length' => 13],
        ]);
        $delivery = $this->mock(BunnyDeliveryService::class);
        $delivery->shouldReceive('videoEmbed')->andReturn(['url' => 'https://video.example/embed']);
        $delivery->shouldReceive('videoPlayback')->andReturn(['url' => 'https://video.example/play']);
        app(\App\Services\PortfolioMediaMutationService::class)->finalize($owner, $item->id);
        $this->assertDatabaseHas('portfolio_media', ['id' => $item->mediaFiles->first()->id, 'width' => 720, 'height' => 1280, 'duration_seconds' => 13]);
    }

    public function test_a_public_page_loads_only_visible_work_on_that_page(): void
    {
        $owner = $this->owner();
        $last = $this->work($owner, 'Oldest');
        $first = $this->work($owner, 'Second');
        $replaced = $this->work($owner, 'Replaced file');
        $hidden = $this->work($owner, 'Hidden');
        $this->approve($owner);
        DB::table('portfolio_media')->where('portfolio_item_id', $replaced->id)->update(['file_path' => 'PORTFOLIO/original.jpg']);
        DB::table('portfolio_items')->where('id', $hidden->id)->update(['hidden_at' => now()]);
        $loaded = [];
        PortfolioMedia::retrieved(function (PortfolioMedia $media) use (&$loaded): void {
            $loaded[] = $media->portfolio_item_id;
        });
        $service = app(PublicPortfolioService::class);
        $page = $service->find($owner->portfolio_slug, 2, 1);
        self::assertSame(['current_page' => 2, 'last_page' => 2, 'per_page' => 1, 'total' => 2], $page['projects_pagination']);
        self::assertSame([$last->public_id], array_column($page['projects'], 'public_id'));
        self::assertEquals([$last->id], $loaded);
        self::assertSame($first->public_id, $service->find($owner->portfolio_slug, 1, 1)['projects'][0]['public_id']);
        self::assertSame([], $service->find($owner->portfolio_slug, 3, 1)['projects']);
    }

    public function test_a_temporary_video_lookup_failure_can_be_retried_but_hidden_work_stays_private(): void
    {
        $owner = $this->owner();
        $item = $this->work($owner, 'Video', ['file_path' => (string) Str::uuid(), 'file_type' => 'video']);
        $this->approveWithReadyVideo($owner);
        $url = app(PublicPortfolioService::class)->find($owner->portfolio_slug)['projects'][0]['media'][0]['video_url'];
        Cache::flush();
        $this->mock(BunnyService::class)->shouldReceive('inspectRemoteVideo')->once()
            ->andReturn(['state' => 'provider_unavailable', 'details' => null]);
        $this->get($url)->assertStatus(503)->assertHeader('Retry-After', '45');
        $item->update(['hidden_at' => now()]);
        $this->get($url)->assertNotFound();
    }

    public function test_approved_version_stays_public_while_an_edit_and_a_new_image_wait_for_review(): void
    {
        $owner = $this->owner();
        $item = $this->work($owner, 'Approved title');
        $this->approve($owner);

        $item->update(['title' => 'Edited title']);
        $added = $item->mediaFiles()->create([
            'file_path' => 'portfolio/added.jpg', 'file_type' => 'image', 'content_sha256' => str_repeat('c', 64),
        ]);
        $item->forceFill(['is_public' => false])->save(); // appendImage un-finalizes the draft

        $this->get(route('portfolio.public', $owner->portfolio_slug))->assertOk()
            ->assertSee('Approved title')->assertDontSee('Edited title')
            ->assertDontSee($added->public_id);
        self::assertSame('pending', $owner->fresh()->portfolio_sharing_status);
        $this->actingAs($owner->fresh(), 'api')->getJson('/api/v1/portfolio-profile')->assertOk()
            ->assertJsonPath('data.sharing_status', 'pending')
            ->assertJsonPath('data.published', true)
            ->assertJsonPath('data.has_unpublished_changes', true)
            ->assertJsonPath('data.public_url', RoknPublicUrl::portfolio($owner->portfolio_slug));
        $publication = app(PortfolioReviewReadService::class)->publication($owner->fresh());
        self::assertNull(app(PublicPortfolioService::class)->mediaForPortfolio(
            $owner->portfolio_slug, $added->public_id, (string) $publication['revision'], $publication['hash']
        ));

        $item->forceFill(['is_public' => true])->save(); // finalize
        $this->approve($owner);
        $this->get(route('portfolio.public', $owner->portfolio_slug))->assertOk()
            ->assertSee('Edited title')->assertDontSee('Approved title');
        self::assertCount(2, app(PublicPortfolioService::class)->find($owner->portfolio_slug)['projects'][0]['media']);
    }

    public function test_pruning_a_stalled_upload_preserves_a_previously_finalized_project(): void
    {
        config(['retention.portfolio_drafts_days' => 30]);
        $owner = $this->owner();
        $this->enrollPortfolioOwner($owner);

        $this->fakePortfolioImages(['portfolio/original.webp', 'portfolio/new-edit.webp', 'portfolio/abandoned.webp']);
        $this->actingAs($owner, 'api');
        $create = fn (string $title): int => $this->postJson('/api/v1/portfolio', [
            'title' => $title,
            'expected_media_count' => 2,
        ])->assertOk()->json('data.id');
        $add = function (int $id, int $width): void {
            $this->post("/api/v1/portfolio/{$id}/media", [
                'file' => UploadedFile::fake()->image('work.jpg', $width, 10)->size(2),
                'file_type' => 'image',
            ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.status', 'ready');
        };

        $established = $create('Finished work');
        $add($established, 10);
        $this->postJson("/api/v1/portfolio/{$established}/finalize")
            ->assertOk()->assertJsonPath('data.upload_state', 'ready');
        $this->approve($owner);
        $this->mock(BunnyDeliveryService::class)->shouldReceive('storageUrl')->andReturn('https://cdn.rokn.test/work.webp');

        $add($established, 11);
        $this->getJson("/api/v1/portfolio/{$established}")
            ->assertOk()->assertJsonPath('data.upload_state', 'uploading');

        $abandoned = $create('Abandoned first upload');
        $add($abandoned, 12);
        $this->travel(31)->days();

        $this->artisan('data:prune-operational', ['--limit' => 100, '--max-seconds' => 0])
            ->assertSuccessful();

        $this->getJson("/api/v1/portfolio/{$established}")
            ->assertOk()->assertJsonCount(2, 'data.media');
        $this->get(route('portfolio.public', $owner->portfolio_slug))->assertOk()->assertSee('Finished work');
        $this->assertDatabaseMissing('portfolio_items', ['id' => $abandoned]);
        self::assertSame([
            ['path' => 'portfolio/abandoned.webp', 'reason' => 'portfolio_draft_abandoned'],
        ], BunnyStorageCleanupCandidate::query()->get(['path', 'reason'])->toArray());
    }

    #[DataProvider('temporaryDraftMediaChanges')]
    public function test_pruning_uses_the_last_media_change_in_a_temporary_draft(bool $removeImage): void
    {
        config(['retention.portfolio_drafts_days' => 30]);
        $this->freezeSecond();
        $owner = $this->owner();
        $this->enrollPortfolioOwner($owner);
        $this->fakePortfolioImages($removeImage
            ? ['portfolio/first.webp', 'portfolio/second.webp']
            : ['portfolio/first.webp', 'portfolio/second.webp', 'portfolio/third.webp']);
        $this->actingAs($owner, 'api');
        $item = $this->postJson('/api/v1/portfolio', [
            'title' => 'Work in progress',
            'expected_media_count' => 3,
        ])->assertOk()->json('data.id');
        $url = "/api/v1/portfolio/{$item}";
        $append = fn (int $width): int => $this->post("{$url}/media", [
            'file' => UploadedFile::fake()->image('work.jpg', $width, 10)->size(2),
            'file_type' => 'image',
        ], ['Accept' => 'application/json'])->assertOk()->json('data.id');
        $append(10);
        $second = $append(11);

        $this->travel(29)->days();
        if ($removeImage) {
            $this->deleteJson("{$url}/media/{$second}")->assertOk();
        } else {
            $append(12);
        }
        $this->travel(2)->days();
        $prune = fn () => $this->artisan('data:prune-operational', ['--limit' => 100, '--max-seconds' => 0])
            ->assertSuccessful();
        $prune();
        $this->getJson($url)->assertOk()->assertJsonCount($removeImage ? 1 : 3, 'data.media');

        $this->travel(29)->days();
        $prune();
        $this->getJson($url)->assertNotFound();
    }

    public static function temporaryDraftMediaChanges(): array
    {
        return [
            'append image' => [false],
            'remove image' => [true],
        ];
    }

    public function test_migration_keeps_legacy_work_with_an_uncertain_upload_history(): void
    {
        $owner = $this->owner();
        $migration = require database_path('migrations/2026_11_26_000001_mark_temporary_portfolio_drafts.php');
        $migration->down();
        $legacy = $this->work($owner, 'Legacy work');
        $legacy->forceFill([
            'is_public' => false,
            'expected_media_count' => 2,
            'updated_at' => now()->subDays(31),
        ])->save();

        $migration->up();
        $migration->up();
        $this->artisan('data:prune-operational', ['--limit' => 100, '--max-seconds' => 0])
            ->expectsOutputToContain('portfolio_drafts=0')->assertSuccessful();

        $this->assertDatabaseHas('portfolio_items', ['id' => $legacy->id, 'is_temporary_draft' => false]);
        self::assertSame(1, $legacy->mediaFiles()->count());
    }

    public function test_hiding_and_deleting_a_project_apply_immediately_without_another_review(): void
    {
        $owner = $this->owner();
        $hidden = $this->work($owner, 'Project to hide');
        $kept = $this->work($owner, 'Project to keep');
        $this->approve($owner);
        $hiddenPage = app(PublicPortfolioService::class)->find($owner->portfolio_slug)['projects'];
        $hiddenPage = collect($hiddenPage)->firstWhere('title', 'Project to hide');
        $mediaUrl = $hiddenPage['media'][0]['image_url'];

        $this->actingAs($owner, 'api')->postJson('/api/v1/portfolio/'.$hidden->id, ['is_public' => false])->assertOk()
            ->assertJsonPath('data.is_public', false)->assertJsonPath('data.is_hidden', true)
            ->assertJsonPath('data.upload_state', 'ready');
        $this->get(route('portfolio.public', $owner->portfolio_slug))->assertOk()
            ->assertDontSee('Project to hide')->assertSee('Project to keep');
        $this->get($hiddenPage['url'])->assertNotFound();
        $this->get($mediaUrl)->assertNotFound();
        $this->getJson('/api/v1/portfolio-profile')->assertJsonPath('data.sharing_status', 'approved')
            ->assertJsonPath('data.has_unpublished_changes', false);

        // Unhiding restores already-approved content without a new review.
        $this->postJson('/api/v1/portfolio/'.$hidden->id, ['is_public' => true])->assertOk()
            ->assertJsonPath('data.is_public', true);
        $this->get(route('portfolio.public', $owner->portfolio_slug))->assertSee('Project to hide');
        $this->getJson('/api/v1/portfolio-profile')->assertJsonPath('data.sharing_status', 'approved');

        $this->deleteJson('/api/v1/portfolio/'.$hidden->id)->assertOk();
        $this->get(route('portfolio.public', $owner->portfolio_slug))->assertOk()
            ->assertDontSee('Project to hide')->assertSee('Project to keep');
        $this->getJson('/api/v1/portfolio-profile')->assertJsonPath('data.sharing_status', 'approved');
        self::assertSame('approved', $owner->fresh()->portfolio_sharing_status);
        self::assertNotNull($kept->fresh());
    }

    public function test_share_previews_have_absolute_open_graph_and_twitter_tags_and_stay_noindex(): void
    {
        $owner = $this->owner(['portfolio_headline' => 'مصمم سوشيال ميديا']);
        $item = $this->work($owner, 'Poster series', ['width' => 1080, 'height' => 1920]);
        $this->approve($owner);

        $response = $this->get(route('portfolio.public', $owner->portfolio_slug))->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive')
            ->assertSee('<meta name="robots" content="noindex,nofollow,noarchive">', false)
            ->assertSee('<meta property="og:type" content="profile">', false)
            ->assertSee('<meta property="og:url" content="'.e(RoknPublicUrl::portfolio($owner->portfolio_slug)).'">', false)
            ->assertSee('<meta property="og:description" content="مصمم سوشيال ميديا">', false)
            ->assertSee('<meta name="twitter:card" content="summary_large_image">', false)
            ->assertSee('<meta property="og:image:width" content="1080">', false)
            ->assertSee('width="1080" height="1920"', false)
            ->assertDontSee('aspect-ratio:16/9;object-fit:cover', false);
        $image = $this->metaContent((string) $response->getContent(), 'og:image');
        self::assertStringStartsWith(RoknPublicUrl::portfolioMedia($owner->portfolio_slug, $item->mediaFiles->first()->public_id).'?', $image);

        $this->mock(BunnyDeliveryService::class)->shouldReceive('storageUrl')
            ->with('portfolio/original.jpg', 600, 3600)->andReturn('https://cdn.rokn.test/original.jpg');
        $this->get($image)->assertRedirect('https://cdn.rokn.test/original.jpg');

        $project = app(PublicPortfolioService::class)->find($owner->portfolio_slug)['projects'][0];
        $this->get($project['url'])->assertOk()
            ->assertSee('<meta property="og:type" content="article">', false)
            ->assertSee('<meta property="og:url" content="'.e($project['url']).'">', false)
            ->assertSee('<meta property="og:image" content="'.e($image).'">', false);
    }

    public function test_public_media_reads_only_the_project_that_owns_the_approved_file(): void
    {
        $owner = $this->owner();
        $target = $this->work($owner, 'Selected publication', ['file_path' => 'portfolio/selected.jpg']);
        $requested = $target->mediaFiles->first();
        $target->mediaFiles()->create([
            'file_path' => 'portfolio/sibling.jpg', 'file_type' => 'image', 'content_sha256' => str_repeat('c', 64),
        ]);
        for ($index = 1; $index < 24; $index++) {
            $other = $this->work($owner, "Other approved project {$index}");
            $other->mediaFiles()->create([
                'file_path' => "portfolio/other-{$index}.jpg", 'file_type' => 'image', 'content_sha256' => str_repeat('d', 64),
            ]);
        }
        $this->approve($owner);
        $page = app(PublicPortfolioService::class)->project($owner->portfolio_slug, $target->public_id);
        $url = $page['project']['media'][0]['image_url'];
        $this->mock(BunnyDeliveryService::class)->shouldReceive('storageUrl')->once()
            ->with('portfolio/selected.jpg', 600, 3600)->andReturn('https://cdn.rokn.test/selected.jpg');

        $loadedProjects = [];
        $loadedMedia = [];
        PortfolioItem::retrieved(function (PortfolioItem $item) use (&$loadedProjects): void {
            $loadedProjects[] = $item->id;
        });
        PortfolioMedia::retrieved(function (PortfolioMedia $media) use (&$loadedMedia): void {
            $loadedMedia[] = $media->id;
        });

        $this->get($url)->assertRedirect('https://cdn.rokn.test/selected.jpg');
        self::assertSame([1, 1], [count($loadedProjects), count($loadedMedia)]);
        self::assertSame([$target->id], $loadedProjects);
        self::assertSame([$requested->id], $loadedMedia);

        $requested->update(['file_path' => 'portfolio/replaced.jpg']);
        $this->get($url)->assertNotFound();
        $this->get($page['project']['url'])->assertOk()->assertSee('Selected publication');
    }

    public function test_video_only_share_pages_use_the_approved_poster_until_the_project_is_hidden(): void
    {
        $owner = $this->owner();
        $guid = (string) Str::uuid();
        $item = $this->work($owner, 'مقدمة موشن', [
            'file_path' => $guid, 'file_type' => 'video', 'width' => 1080, 'height' => 1920,
        ]);
        $this->approveWithReadyVideo($owner);

        $portfolioUrl = RoknPublicUrl::portfolio($owner->portfolio_slug);
        $projectUrl = RoknPublicUrl::portfolioProject($owner->portfolio_slug, $item->public_id);
        $profile = $this->get($portfolioUrl)->assertOk();
        $poster = $this->metaContent((string) $profile->getContent(), 'og:image');
        self::assertStringStartsWith(RoknPublicUrl::portfolioMedia($owner->portfolio_slug, $item->mediaFiles->first()->public_id).'?', $poster);
        self::assertStringContainsString('variant=poster', $poster);

        foreach ([$profile, $this->get($projectUrl)->assertOk()] as $page) {
            $page->assertSee('<meta property="og:image" content="'.e($poster).'">', false)
                ->assertSee('<meta name="twitter:image" content="'.e($poster).'">', false)
                ->assertDontSee('property="og:image:width"', false)
                ->assertDontSee('property="og:image:height"', false);
        }

        $this->mock(BunnyDeliveryService::class)->shouldReceive('videoThumbnail')->once()
            ->with($guid, 'thumbnail.jpg', 3600)->andReturn(['url' => 'https://stream.rokn.test/poster.jpg']);
        $redirect = $this->get($poster)->assertRedirect('https://stream.rokn.test/poster.jpg');
        self::assertTrue($redirect->headers->hasCacheControlDirective('no-store'));

        $this->actingAs($owner, 'api')->postJson('/api/v1/portfolio/'.$item->id, ['is_public' => false])->assertOk();
        auth('api')->forgetUser();
        $this->get($projectUrl)->assertNotFound();
        $this->get($poster)->assertNotFound();
    }

    public function test_project_page_is_shareable_only_for_approved_visible_projects_and_lazy_loads_video(): void
    {
        $owner = $this->owner();
        $item = $this->work($owner, 'Brand identity', ['width' => 800, 'height' => 600]);
        $item->update(['description' => "سطر أول\nسطر <b>ثاني</b>", 'role' => 'مصمم', 'tools' => ['Figma'], 'external_url' => 'https://example.com/work']);
        $item->mediaFiles()->create(['file_path' => (string) Str::uuid(), 'file_type' => 'video', 'content_sha256' => str_repeat('d', 64)]);
        $projectUrl = RoknPublicUrl::portfolioProject($owner->portfolio_slug, $item->fresh()->public_id);
        $this->get($projectUrl)->assertNotFound(); // never approved

        $this->approveWithReadyVideo($owner);
        $this->get($projectUrl)->assertOk()
            ->assertSee('Brand identity')->assertSee('مصمم')->assertSee('Figma')
            ->assertSee('https://example.com/work')
            ->assertSee('سطر أول<br />', false)->assertSee('&lt;b&gt;ثاني&lt;/b&gt;', false)
            ->assertSee('width="800" height="600"', false)
            ->assertSee('data-video-src=', false)->assertSee('variant=poster', false)
            ->assertDontSee('<iframe', false);
        $this->get(route('portfolio.public', $owner->portfolio_slug))->assertSee(e($projectUrl), false);

        $later = $this->work($owner, 'Added after approval');
        $this->get(RoknPublicUrl::portfolioProject($owner->portfolio_slug, $later->public_id))->assertNotFound();
        $other = $this->work($this->owner(), 'Other owner work');
        $this->get(RoknPublicUrl::portfolioProject($owner->portfolio_slug, $other->public_id))->assertNotFound();
        $this->get(RoknPublicUrl::portfolioProject($owner->portfolio_slug, (string) Str::uuid()))->assertNotFound();
        $item->update(['hidden_at' => now()]);
        $this->get($projectUrl)->assertNotFound();
        $item->update(['hidden_at' => null]);
        $this->get($projectUrl)->assertOk();
        $owner->forceFill(['portfolio_sharing_suspended_at' => now()])->save();
        $this->get($projectUrl)->assertNotFound();
    }

    public function test_owner_api_marks_only_projects_whose_public_page_answers_as_live(): void
    {
        $owner = $this->owner();
        $approved = $this->work($owner, 'Approved work');
        $this->approve($owner);
        $later = $this->work($owner, 'Added after approval');

        $live = fn (): array => collect(
            $this->actingAs($owner->fresh(), 'api')->getJson('/api/v1/portfolio?summary=1')->assertOk()->json('data')
        )->pluck('is_live', 'id')->sortKeys()->all();
        self::assertSame([$approved->id => true, $later->id => false], $live());
        $this->get(RoknPublicUrl::portfolioProject($owner->portfolio_slug, $later->public_id))->assertNotFound();
        $this->actingAs($owner->fresh(), 'api')->getJson('/api/v1/portfolio/'.$later->id)->assertOk()
            ->assertJsonPath('data.is_live', false);

        $approved->update(['hidden_at' => now()]);
        self::assertSame([$approved->id => false, $later->id => false], $live());
        $approved->update(['hidden_at' => null]);
        $this->approve($owner);
        self::assertSame([$approved->id => true, $later->id => true], $live());
        $owner->forceFill(['portfolio_sharing_suspended_at' => now()])->save();
        self::assertSame([$approved->id => false, $later->id => false], $live());
    }

    public function test_new_certificate_qr_points_at_a_live_portfolio_while_a_newer_draft_waits(): void
    {
        $owner = $this->owner();
        $this->work($owner, 'Approved work');
        $this->approve($owner);
        $this->work($owner, 'Waiting for review');
        self::assertSame('pending', app(PortfolioReviewReadService::class)->status($owner->fresh()));

        $qr = app(CertificateQrDestinationService::class)->forIssuance($owner->fresh(), (string) Str::uuid(), hasPassedProjects: true);
        self::assertSame('portfolio', $qr['type']);
        self::assertSame(RoknPublicUrl::portfolio($owner->portfolio_slug), $qr['url']);

        $owner->forceFill(['portfolio_sharing_suspended_at' => now()])->save();
        $publicId = (string) Str::uuid();
        $qr = app(CertificateQrDestinationService::class)->forIssuance($owner->fresh(), $publicId, hasPassedProjects: true);
        self::assertSame(['certificate', RoknPublicUrl::certificate($publicId)], [$qr['type'], $qr['url']]);
    }

    public function test_media_redirects_are_not_cached_or_setting_cookies_and_poster_uses_the_stream_thumbnail(): void
    {
        $owner = $this->owner();
        $item = $this->work($owner, 'Reel');
        $guid = (string) Str::uuid();
        $item->mediaFiles()->create(['file_path' => $guid, 'file_type' => 'video', 'content_sha256' => str_repeat('e', 64)]);
        $this->approveWithReadyVideo($owner);
        $media = app(PublicPortfolioService::class)->find($owner->portfolio_slug)['projects'][0]['media'];
        $delivery = $this->mock(BunnyDeliveryService::class);
        $delivery->shouldReceive('storageUrl')->with('portfolio/original.jpg', 600, 3600)
            ->andReturn('https://cdn.rokn.test/original.jpg');
        $delivery->shouldReceive('videoThumbnail')->once()->with($guid, 'thumbnail.jpg', 3600)
            ->andReturn(['url' => 'https://stream.rokn.test/thumb.jpg']);

        $image = $this->get($media[0]['image_url'])->assertRedirect('https://cdn.rokn.test/original.jpg');
        $poster = $this->get($media[1]['poster_url'])->assertRedirect('https://stream.rokn.test/thumb.jpg');
        foreach ([$image, $poster] as $redirect) {
            self::assertTrue($redirect->headers->hasCacheControlDirective('no-store'));
            self::assertFalse($redirect->headers->hasCacheControlDirective('public'));
            self::assertSame([], $redirect->headers->getCookies());
        }
        $this->get($media[0]['image_url'].'&variant=original')->assertNotFound();
        $this->get(route('portfolio.media', [$owner->portfolio_slug, $item->mediaFiles->first()->public_id]))->assertNotFound();
    }

    public function test_browsing_public_portfolio_media_does_not_use_the_visitor_report_quota(): void
    {
        $owner = $this->owner();
        for ($index = 1; $index <= 4; $index++) {
            $this->work($owner, "Project {$index}");
        }
        $this->approve($owner);

        $profileUrl = RoknPublicUrl::portfolio($owner->portfolio_slug);
        $page = $this->get($profileUrl)->assertOk();
        $projects = app(PublicPortfolioService::class)->find($owner->portfolio_slug)['projects'];
        self::assertCount(4, $projects);
        $this->mock(BunnyDeliveryService::class)->shouldReceive('storageUrl')->times(4)
            ->with('portfolio/original.jpg', 600, 3600)->andReturn('https://cdn.rokn.test/original.jpg');
        foreach ($projects as $project) {
            $imageUrl = $project['cover']['image_url'];
            $page->assertSee(e($imageUrl), false);
            $this->get($imageUrl)->assertRedirect('https://cdn.rokn.test/original.jpg');
        }

        $reportUrl = route('portfolio.report', $owner->portfolio_slug);
        $payload = ['message' => 'محتوى يحتاج مراجعة فريق ركن'];
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->post($reportUrl, $payload)->assertRedirect($profileUrl);
        }
        $this->post($reportUrl, $payload)->assertStatus(429)->assertHeader('Retry-After');
        $this->assertDatabaseCount('feedback_reports', 1);
        $this->get($profileUrl)->assertOk();
    }

    public function test_public_pages_present_the_work_without_course_or_review_labels(): void
    {
        $owner = $this->owner();
        $course = new Course;
        $course->forceFill(['tenant_id' => 1, 'name_ar' => 'كورس التصميم', 'name_en' => 'Design'])->save();
        $passedProject = Project::factory()->create();
        $this->submission($owner, $passedProject, 'passed');
        $item = $this->work($owner, 'Passed project');
        $item->forceFill(['source_project_id' => $passedProject->id, 'course_id' => $course->id])->save();
        $this->approve($owner);

        $project = collect(app(PublicPortfolioService::class)->find($owner->portfolio_slug)['projects'])->firstWhere('title', 'Passed project');
        self::assertArrayNotHasKey('verified', $project);
        self::assertArrayNotHasKey('certificate_url', $project);
        foreach ([route('portfolio.public', $owner->portfolio_slug), $project['url']] as $url) {
            $this->get($url)->assertOk()
                ->assertDontSee('مشروع اتراجع في ركن')
                ->assertDontSee('عرض الشهادة')
                ->assertDontSee('من كورس');
        }
    }

    public function test_public_pages_show_no_learner_contact_links(): void
    {
        $owner = $this->owner();
        $this->work($owner, 'Work');
        $this->actingAs($owner, 'api')->putJson('/api/v1/portfolio-profile', ['portfolio_links' => [
            ['label' => 'Behance', 'url' => 'https://www.behance.net/someone'],
            ['label' => 'WhatsApp', 'url' => 'https://wa.me/201001234567'],
        ]])->assertOk();
        $this->approve($owner);

        $this->get(route('portfolio.public', $owner->portfolio_slug))->assertOk()
            ->assertDontSee('behance.net/someone')
            ->assertDontSee('wa.me/201001234567');
    }

    public function test_adjacent_moves_preserve_unloaded_ties_and_replay_once(): void
    {
        $owner = $this->owner();
        $items = collect(range(1, 31))->map(fn ($n) => $owner->portfolioItems()->create(['title' => "Work {$n}"]));
        $order = $items->reverse()->pluck('id')->values()->all();
        [$first, $second] = $order;
        $url = "/api/v1/portfolio/{$first}/move";
        $payload = ['neighbor_id' => $second, 'direction' => 1];
        $this->actingAs($owner, 'api')->postJson($url, $payload)->assertOk();
        $this->postJson($url, $payload)->assertOk();
        $this->postJson($url, ['neighbor_id' => end($order), 'direction' => 1])->assertConflict();
        [$order[0], $order[1]] = [$order[1], $order[0]];
        $this->assertSame($order, $owner->portfolioItems()->orderBy('sort_order')->orderByDesc('id')->pluck('id')->all());
    }

    public function test_adjacent_projects_tied_at_the_maximum_remain_inside_the_position_range(): void
    {
        $owner = $this->owner();
        $maximum = (int) config('learner_contracts.portfolio_order.max_position');
        $older = $owner->portfolioItems()->create(['title' => 'Older', 'sort_order' => $maximum]);
        $newer = $owner->portfolioItems()->create(['title' => 'Newer', 'sort_order' => $maximum]);
        $this->actingAs($owner, 'api')->postJson("/api/v1/portfolio/{$newer->id}/move", [
            'neighbor_id' => $older->id, 'direction' => 1,
        ])->assertOk();
        $this->assertSame($maximum - 1, $older->fresh()->sort_order);
        $this->assertSame($maximum, $newer->fresh()->sort_order);
    }

    public function test_cover_featured_order_and_skills_alias_follow_the_owner(): void
    {
        $owner = $this->owner();
        $first = $this->work($owner, 'First project');
        $second = $this->work($owner, 'Second project');
        $coverMedia = $second->mediaFiles()->create([
            'file_path' => 'portfolio/cover.jpg', 'file_type' => 'image', 'content_sha256' => str_repeat('f', 64),
        ]);
        $this->actingAs($owner, 'api')->postJson('/api/v1/portfolio/'.$second->id, [
            'cover_media_id' => $first->mediaFiles->first()->id,
        ])->assertUnprocessable();
        $this->postJson('/api/v1/portfolio/'.$second->id, [
            'cover_media_id' => $coverMedia->id, 'skills' => ['Figma', 'Photoshop'],
        ])->assertOk()
            ->assertJsonPath('data.cover_media_id', $coverMedia->id)
            ->assertJsonPath('data.tools', ['Figma', 'Photoshop'])
            ->assertJsonPath('data.skills', ['Figma', 'Photoshop'])
            ->assertJsonPath('data.public_id', $second->public_id);
        $this->getJson('/api/v1/portfolio?summary=1&pagination_mode=cursor&per_page=1')
            ->assertOk()->assertJsonPath('data.0.id', $second->id)
            ->assertJsonCount(1, 'data.0.media')
            ->assertJsonPath('data.0.media.0.id', $coverMedia->id);
        $this->approve($owner);

        $projects = app(PublicPortfolioService::class)->find($owner->portfolio_slug)['projects'];
        self::assertSame('Second project', $projects[0]['title']);
        self::assertStringContainsString($coverMedia->public_id, $projects[0]['cover']['image_url']);
        self::assertSame(['Figma', 'Photoshop'], $projects[0]['tools']);

        // Featuring reorders approved work immediately; nothing new needs review.
        $this->postJson('/api/v1/portfolio/'.$first->id, ['is_featured' => true])->assertOk();
        $projects = app(PublicPortfolioService::class)->find($owner->portfolio_slug)['projects'];
        self::assertSame('First project', $projects[0]['title']);
        self::assertTrue($projects[0]['is_featured']);
        self::assertSame('approved', $owner->fresh()->portfolio_sharing_status);
    }

    public function test_a_pre_publication_approval_survives_the_first_edit(): void
    {
        $owner = $this->owner();
        $item = $this->work($owner, 'Approved before publications');
        $snapshot = app(PortfolioReviewReadService::class)->snapshot($owner->fresh());
        DB::table('users')->where('id', $owner->id)->update([
            'portfolio_sharing_status' => 'approved', 'portfolio_approved_hash' => $snapshot['hash'],
        ]);
        self::assertSame(0, DB::table('portfolio_publications')->count());

        $item->update(['title' => 'Edited before any public read']);

        self::assertSame(1, DB::table('portfolio_publications')->count());
        $this->get(route('portfolio.public', $owner->portfolio_slug))->assertOk()
            ->assertSee('Approved before publications')->assertDontSee('Edited before any public read');
        $stored = DB::table('portfolio_publications')->where('user_id', $owner->id)->first();
        self::assertSame($snapshot['hash'], PortfolioReviewReadService::hashContent(json_decode($stored->content, true)));
    }

    public function test_rejecting_a_draft_keeps_the_published_version_but_rejecting_live_content_takes_it_down(): void
    {
        $owner = $this->owner();
        $item = $this->work($owner, 'Live work');
        $this->approve($owner);
        $item->update(['title' => 'Rejected edit']);
        $this->decide($owner, 'rejected', 'لا يناسب');
        $this->get(route('portfolio.public', $owner->portfolio_slug))->assertOk()->assertSee('Live work');
        $this->actingAs($owner->fresh(), 'api')->getJson('/api/v1/portfolio-profile')
            ->assertJsonPath('data.sharing_status', 'rejected')->assertJsonPath('data.published', true);

        $item->update(['title' => 'Live work']);
        // Restoring the live content leaves nothing to review: the change's
        // reconcile signal stores that, no owner read is needed.
        self::assertSame('approved', $owner->fresh()->portfolio_sharing_status);
        self::assertSame('approved', app(PortfolioReviewReadService::class)->ownerState($owner)['sharing_status']);
        $this->decide($owner, 'rejected', 'مخالفة');
        $this->get(route('portfolio.public', $owner->portfolio_slug))->assertNotFound();
    }

    public function test_migration_backfills_project_public_ids_and_resumes(): void
    {
        $owner = $this->owner();
        $migration = require database_path('migrations/2026_10_17_140500_add_portfolio_publications.php');
        $migration->down();
        $id = DB::table('portfolio_items')->insertGetId([
            'user_id' => $owner->id, 'title' => 'Legacy row', 'is_public' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $migration->up();
        $migration->up();
        self::assertTrue(Str::isUuid((string) DB::table('portfolio_items')->where('id', $id)->value('public_id')));
        self::assertNull(DB::table('portfolio_items')->where('id', $id)->value('hidden_at'));
        self::assertSame(0, DB::table('portfolio_publications')->count());
    }

    private function metaContent(string $html, string $property): string
    {
        self::assertSame(1, preg_match('/<meta property="'.preg_quote($property, '/').'" content="([^"]+)">/', $html, $match));

        return html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5);
    }

    private function submission(User $owner, Project $project, string $status): void
    {
        DB::table('project_submissions')->insert([
            'public_id' => (string) Str::uuid(), 'user_id' => $owner->id, 'project_id' => $project->id,
            'idempotency_key' => (string) Str::uuid(), 'review_status' => $status,
            'submitted_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function approve(User $owner): void
    {
        $this->decide($owner, 'approved');
    }

    /** Video readiness comes from Bunny's API; fake a playable provider status. */
    private function approveWithReadyVideo(User $owner): void
    {
        Cache::flush();
        $this->mock(BunnyService::class)->shouldReceive('inspectRemoteVideo')
            ->andReturn(['state' => 'ok', 'details' => ['status' => 4], 'http_status' => 200]);
        $delivery = $this->mock(BunnyDeliveryService::class);
        $delivery->shouldReceive('storageUrl')->andReturn('https://cdn.rokn.test/ready.jpg');
        $delivery->shouldReceive('videoEmbed')->andReturn(['url' => 'https://iframe.rokn.test/embed', 'expires_at' => null]);
        $delivery->shouldReceive('videoPlayback')->andReturn(['url' => 'https://stream.rokn.test/play.m3u8', 'expires_at' => null]);
        $snapshot = app(PortfolioReviewReadService::class)->snapshot($owner->fresh());
        app(PortfolioModerationService::class)->decide(
            $owner->fresh(), $this->owner(['role' => 'admin']), $snapshot['revision'], $snapshot['hash'], 'approved', null
        );
        $this->app->forgetInstance(BunnyDeliveryService::class);
        $this->app->forgetInstance(BunnyService::class);
    }

    private function decide(User $owner, string $decision, ?string $reason = null): void
    {
        $snapshot = app(PortfolioReviewReadService::class)->snapshot($owner->fresh());
        $this->mock(BunnyDeliveryService::class)->shouldReceive('storageUrl')
            ->andReturn('https://cdn.rokn.test/ready.jpg');
        app(PortfolioModerationService::class)->decide(
            $owner->fresh(), $this->owner(['role' => 'admin']), $snapshot['revision'], $snapshot['hash'], $decision, $reason
        );
        $this->app->forgetInstance(BunnyDeliveryService::class);
    }

    private function enrollPortfolioOwner(User $owner): void
    {
        $course = Course::factory()->create(Schema::hasColumn('courses', 'tenant_id') ? ['tenant_id' => 1] : []);
        CourseEnrollment::query()->forceCreate([
            ...(Schema::hasColumn('course_enrollments', 'tenant_id') ? ['tenant_id' => 1] : []),
            'user_id' => $owner->id,
            'course_id' => $course->id,
            'enrolled_at' => now(),
            'is_active' => true,
        ]);
    }

    private function fakePortfolioImages(array $paths): void
    {
        $this->mock(BunnyService::class)->shouldReceive('uploadFileToStorage')->times(count($paths))
            ->andReturnUsing(function () use (&$paths): string {
                $path = array_shift($paths);
                self::assertTrue(app(BunnyMediaRegistry::class)->queueStorageCleanup($path, 'portfolio_upload_unpublished'));

                return $path;
            });
        $this->mock(BunnyDeliveryService::class)->shouldReceive('storageUrl')->andReturn('https://cdn.rokn.test/work.webp');
    }

    private function owner(array $attributes = []): User
    {
        return User::query()->forceCreate($attributes + [
            'name' => 'Owner '.Str::uuid(), 'email' => Str::uuid().'@rokn.test',
            'role' => 'client', 'active' => true, 'portfolio_slug' => 'rokn-'.strtolower(Str::random(24)),
        ]);
    }

    private function work(User $owner, string $title, array $media = []): PortfolioItem
    {
        $item = PortfolioItem::query()->create(['user_id' => $owner->id, 'title' => $title, 'is_public' => true]);
        $item->mediaFiles()->create($media + [
            'file_path' => 'portfolio/original.jpg', 'file_type' => 'image', 'content_sha256' => str_repeat('a', 64),
        ]);

        return $item->fresh(['mediaFiles']);
    }
}
