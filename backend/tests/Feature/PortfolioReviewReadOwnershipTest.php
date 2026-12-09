<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\PortfolioItem;
use App\Models\PortfolioPublication;
use App\Models\User;
use App\Services\BunnyDeliveryService;
use App\Services\CertificateQrDestinationService;
use App\Services\PortfolioModerationService;
use App\Services\PortfolioReviewReadService;
use App\Services\PublicPortfolioService;
use App\Support\RoknPublicUrl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class PortfolioReviewReadOwnershipTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mock(BunnyDeliveryService::class)->shouldReceive('storageUrl')
            ->andReturnUsing(fn (string $path) => 'https://cdn.rokn.test/'.$path);
    }

    public function test_readers_keep_the_published_link_for_changed_content_without_mutating_review(): void
    {
        [$owner, $item] = $this->approvedWork();
        $before = $owner->getAttributes();
        DB::table('portfolio_items')->where('id', $item->id)->update(['title' => 'Changed outside the editor']);
        $this->forbidWriterResolution();

        DB::enableQueryLog();
        DB::flushQueryLog();
        $reader = app(PortfolioReviewReadService::class);
        self::assertSame('pending', $reader->status($owner));
        // The approved publication stays live while the change waits for review.
        self::assertSame(RoknPublicUrl::portfolio($owner->portfolio_slug), $reader->publicUrlFor($owner));
        self::assertSame(RoknPublicUrl::portfolio($owner->portfolio_slug), $owner->profile_deeplink);
        self::assertSame('Selected work', $reader->livePublication($owner)['projects'][0]['content']['item']['title']);
        // A new certificate's QR follows the live publication, not the draft.
        self::assertSame('portfolio', app(CertificateQrDestinationService::class)
            ->forIssuance($owner, (string) Str::uuid(), hasPassedProjects: true)['type']);
        $this->assertOnlyReadQueries();
        self::assertSame($before, $owner->fresh()->getAttributes());
    }

    public function test_hiding_the_last_published_work_removes_the_share_action_and_new_certificate_portfolio_link(): void
    {
        [$owner, $item] = $this->approvedWork();
        $item->update(['hidden_at' => now()]);
        $reader = app(PortfolioReviewReadService::class);
        self::assertFalse($reader->ownerState($owner)['published']);
        self::assertNull($reader->publicUrlFor($owner));
        self::assertNotSame('portfolio', app(CertificateQrDestinationService::class)
            ->forIssuance($owner, (string) Str::uuid(), true)['type']);
    }

    public function test_explicit_reconciliation_revokes_drift_once_and_preserves_the_work(): void
    {
        [$owner, $item] = $this->approvedWork();
        $revision = (int) $owner->portfolio_sharing_revision;
        DB::table('portfolio_items')->where('id', $item->id)->update(['description' => 'Bulk edit']);
        $moderation = app(PortfolioModerationService::class);

        self::assertSame('pending', $moderation->reconcile($owner));
        self::assertSame($revision + 1, (int) $owner->portfolio_sharing_revision);
        self::assertNull($owner->portfolio_approved_hash);
        self::assertSame('pending', $moderation->reconcile($owner));
        self::assertSame($revision + 1, (int) $owner->fresh()->portfolio_sharing_revision);
        self::assertNotNull($item->fresh());
        self::assertSame(1, $item->mediaFiles()->count());
    }

    public function test_stale_reconciliation_cannot_revoke_a_newer_review_decision(): void
    {
        [$owner, $item] = $this->approvedWork();
        $stale = $owner->fresh();
        $item->update(['title' => 'New version approved after the old read']);
        $this->approve($owner->fresh());
        $approved = $owner->fresh()->getAttributes();

        // The stale model's content equals the newer publication; its guarded write is a no-op.
        self::assertSame('approved', app(PortfolioModerationService::class)->reconcile($stale));
        self::assertSame($approved, $owner->fresh()->getAttributes());
        self::assertSame('approved', app(PortfolioReviewReadService::class)->status($owner->fresh()));
    }

    public function test_accessor_uses_current_approved_slug_not_a_stale_models_slug(): void
    {
        [$owner] = $this->approvedWork();
        $stale = $owner->fresh();
        $newSlug = 'rokn-'.strtolower(Str::random(24));
        $owner->update(['portfolio_slug' => $newSlug]);
        $this->approve($owner->fresh());
        $this->forbidWriterResolution();

        DB::enableQueryLog();
        DB::flushQueryLog();
        self::assertSame(RoknPublicUrl::portfolio($newSlug), $stale->profile_deeplink);
        $this->assertOnlyReadQueries();

        $owner->delete();
        self::assertNull($stale->profile_deeplink);
        self::assertNull((new User)->profile_deeplink);
    }

    public function test_valid_approval_reads_and_certificate_issuance_do_not_consume_a_revision(): void
    {
        [$owner] = $this->approvedWork();
        $before = $owner->getAttributes();
        $this->forbidWriterResolution();

        DB::enableQueryLog();
        DB::flushQueryLog();
        $reader = app(PortfolioReviewReadService::class);
        self::assertSame($owner->portfolio_approved_hash, $reader->snapshot($owner)['hash']);
        self::assertSame('approved', $reader->status($owner));
        self::assertSame(RoknPublicUrl::portfolio($owner->portfolio_slug), $owner->profile_deeplink);
        self::assertSame('portfolio', app(CertificateQrDestinationService::class)
            ->forIssuance($owner, (string) Str::uuid(), hasPassedProjects: true)['type']);
        $this->assertOnlyReadQueries();
        self::assertSame($before, $owner->fresh()->getAttributes());
    }

    public function test_public_and_admin_preview_read_drift_without_rewriting_the_review(): void
    {
        [$owner, $item] = $this->approvedWork();
        $revision = (int) $owner->portfolio_sharing_revision;
        $before = $owner->getAttributes();
        DB::table('portfolio_items')->where('id', $item->id)->update(['description' => 'Needs another review']);
        $this->forbidWriterResolution();
        DB::enableQueryLog();
        DB::flushQueryLog();
        $public = app(PublicPortfolioService::class);

        $published = $public->find($owner->portfolio_slug);
        self::assertNull($published['projects'][0]['description']);
        $preview = $public->adminPreview($owner);
        self::assertArrayNotHasKey('review', $preview);
        self::assertNull($preview['projects'][0]['description']);
        $this->assertOnlyReadQueries();
        self::assertSame($before, $owner->fresh()->getAttributes());
    }

    public function test_account_approval_without_publication_cannot_expose_work_or_write_on_get(): void
    {
        $owner = $this->owner();
        $item = PortfolioItem::query()->create(['user_id' => $owner->id, 'title' => 'Legacy approved work', 'is_public' => true]);
        $item->mediaFiles()->create(['file_path' => 'portfolio/legacy.jpg', 'file_type' => 'image', 'content_sha256' => str_repeat('a', 64)]);
        $snapshot = app(PortfolioReviewReadService::class)->snapshot($owner->fresh());
        DB::table('users')->where('id', $owner->id)->update([
            'portfolio_sharing_status' => 'approved', 'portfolio_approved_hash' => $snapshot['hash'],
        ]);
        $owner = $owner->fresh();
        $before = $owner->getAttributes();
        $this->forbidWriterResolution();
        DB::enableQueryLog();
        DB::flushQueryLog();
        $public = app(PublicPortfolioService::class);
        self::assertNull($public->find($owner->portfolio_slug));
        self::assertSame([], $public->adminPreview($owner)['projects']);
        self::assertSame('pending', app(PortfolioReviewReadService::class)->status($owner));
        self::assertNull(app(PortfolioReviewReadService::class)->publicUrlFor($owner));
        $this->assertOnlyReadQueries();
        self::assertSame($before, $owner->fresh()->getAttributes());
        self::assertSame(0, PortfolioPublication::query()->count());
    }

    public function test_inactive_owner_keeps_the_recorded_decision_without_a_public_link(): void
    {
        [$owner] = $this->approvedWork();
        // Existing rows can retain approval when a bulk update bypasses the model observer.
        DB::table('users')->where('id', $owner->id)->update(['active' => false]);
        self::assertSame('approved', $owner->fresh()->portfolio_sharing_status);
        self::assertNull(app(PublicPortfolioService::class)->find($owner->portfolio_slug));
        self::assertNull(app(PortfolioReviewReadService::class)->publicUrlFor($owner));
    }

    public function test_disabling_an_approved_owner_normally_invalidates_the_decision_and_hides_the_link(): void
    {
        [$owner] = $this->approvedWork();
        $owner->forceFill(['active' => false])->save();
        self::assertSame('pending', $owner->fresh()->portfolio_sharing_status);
        self::assertNull(app(PublicPortfolioService::class)->find($owner->portfolio_slug));
        self::assertNull(app(PortfolioReviewReadService::class)->publicUrlFor($owner));
    }

    private function approvedWork(): array
    {
        $owner = $this->owner();
        $item = PortfolioItem::query()->create([
            'user_id' => $owner->id, 'title' => 'Selected work', 'is_public' => true,
        ]);
        $item->mediaFiles()->create([
            'file_path' => 'portfolio/original.jpg', 'file_type' => 'image',
            'content_sha256' => str_repeat('a', 64),
        ]);
        $this->approve($owner->fresh());

        return [$owner->fresh(), $item->fresh()];
    }

    private function approve(User $owner): void
    {
        app(\App\Services\PortfolioMediaMutationService::class)->finalize($owner, $owner->portfolioItems()->sole()->id, true);
    }

    private function owner(string $role = 'client'): User
    {
        return User::query()->forceCreate([
            'name' => 'Owner '.Str::uuid(), 'email' => Str::uuid().'@rokn.test',
            'role' => $role, 'active' => true, 'portfolio_slug' => 'rokn-'.strtolower(Str::random(24)),
        ]);
    }

    private function forbidWriterResolution(): void
    {
        $this->app->bind(PortfolioModerationService::class, static function (): never {
            throw new \LogicException('Read-only consumers must not resolve portfolio moderation');
        });
    }

    private function assertOnlyReadQueries(): void
    {
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        self::assertNotEmpty($queries);
        foreach ($queries as $query) {
            self::assertMatchesRegularExpression('/^\s*(select|pragma)\b/i', $query['query']);
        }
    }
}
