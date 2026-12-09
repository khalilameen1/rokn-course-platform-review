<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\FeedbackReport;
use App\Models\PortfolioPublication;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * One review covers the exact selected profile, projects and media revision.
 * An approval also becomes the publication that stays live while later
 * drafts wait for review (see PortfolioReviewReadService).
 */
final class PortfolioModerationService
{
    public const RECONCILE_SIGNAL = 'portfolio.sharing.reconcile';

    public function __construct(
        private readonly PortfolioReviewReadService $reviews,
        private readonly PortfolioShareIdentityService $shareIdentity,
        private readonly SupportCaseService $cases
    ) {}

    /**
     * Content changed: the draft waits for review again. When a publication
     * is live, the change may leave nothing new to review (only removals), so
     * the stored state is reconciled after commit by a durable internal
     * signal (transactional outbox) instead of by the owner's next GET.
     */
    public static function invalidate(int $userId, ?int $expectedRevision = null): void
    {
        $query = DB::table('users')->where('id', $userId);
        if ($expectedRevision !== null) {
            $query->where('portfolio_sharing_revision', $expectedRevision);
        }
        $changed = $query->update([
            'portfolio_sharing_status' => 'pending',
            'portfolio_sharing_revision' => DB::raw('portfolio_sharing_revision + 1'),
            'portfolio_approved_hash' => null,
            'portfolio_sharing_rejection_reason' => null,
        ]);
        if ($changed < 1 || ! PortfolioPublication::query()->where('user_id', $userId)->exists()) {
            return;
        }
        $revision = (int) DB::table('users')->where('id', $userId)->value('portfolio_sharing_revision');
        app(InternalSignalService::class)->record(
            self::RECONCILE_SIGNAL,
            "user:{$userId}:revision:{$revision}",
            ['user_id' => $userId, 'revision' => $revision],
            User::class,
            $userId
        );
    }

    /** Persist the review state a content change left behind (the signal handler). */
    public function reconcileAfterChange(int $userId): void
    {
        $user = User::query()->find($userId);
        if ($user) {
            $this->reconcile($user);
        }
    }

    /**
     * Model hooks call this before a change moves the draft. A portfolio that
     * was approved before publications were stored keeps its approved content
     * live instead of disappearing on the first edit.
     */
    public static function preserveLegacyPublication(int $userId): void
    {
        if ($userId < 1) {
            return;
        }
        try {
            $state = DB::table('users')->where('id', $userId)
                ->first(['portfolio_sharing_status', 'portfolio_approved_hash']);
            if (! $state || $state->portfolio_sharing_status !== 'approved' || ! $state->portfolio_approved_hash
                || PortfolioPublication::query()->where('user_id', $userId)->exists()) {
                return;
            }
            $user = User::query()->find($userId);
            if ($user) {
                app(self::class)->ensurePublication($user);
            }
        } catch (Throwable $exception) {
            // Never block the owner's own edit; the stored approval simply
            // stops matching and the portfolio waits for review as before.
            report($exception);
        }
    }

    /** Store a pre-publication approval as the publication while it still matches. */
    public function ensurePublication(User $user, ?array $snapshot = null): void
    {
        if ($user->portfolio_sharing_status !== 'approved' || ! $user->portfolio_approved_hash
            || PortfolioPublication::query()->where('user_id', $user->id)->exists()) {
            return;
        }
        $snapshot ??= $this->reviews->snapshot($user);
        if (hash_equals((string) $user->portfolio_approved_hash, $snapshot['hash'])) {
            $this->publish((int) $user->id, $snapshot, $user->portfolio_reviewed_by ? (int) $user->portfolio_reviewed_by : null);
        }
    }

    /** Persist revocation after content drift; callers opt into this write explicitly. */
    public function reconcile(User $user, ?array $snapshot = null): string
    {
        $snapshot ??= $this->reviews->snapshot($user);
        $this->ensurePublication($user, $snapshot);
        $status = $this->reviews->status($user, $snapshot);
        if ($user->portfolio_sharing_status === 'approved' && $status === 'pending') {
            // Keep the revision guard: an older reader must not revoke a newer
            // review decision that committed while it was inspecting content.
            self::invalidate((int) $user->id, (int) $user->portfolio_sharing_revision);
            $user->refresh();
        } elseif ($status === 'approved' && ($user->portfolio_sharing_status !== 'approved'
            || ! hash_equals((string) $user->portfolio_approved_hash, $snapshot['hash']))) {
            // The draft equals the live publication (only removals since the
            // last approval): there is nothing left in the review queue.
            DB::table('users')->where('id', $user->id)
                ->where('portfolio_sharing_revision', (int) $user->portfolio_sharing_revision)
                ->update([
                    'portfolio_sharing_status' => 'approved',
                    'portfolio_approved_hash' => $snapshot['hash'],
                    'portfolio_sharing_rejection_reason' => null,
                ]);
            $user->refresh();
        }

        return $status;
    }

    /** The caller holds the owner lock. Only the selected work replaces its published version. */
    public function publishItem(User $owner, int $itemId): void
    {
        abort_if(! $owner->active || $owner->portfolio_sharing_suspended_at !== null, 403);
        $this->shareIdentity->ensure($owner);
        $owner->refresh();
        $snapshot = $this->reviews->snapshot($owner, $itemId);
        $entry = collect($snapshot['content']['projects'])->firstWhere('item.id', $itemId);
        abort_unless($entry, 409);
        $current = $this->reviews->publication($owner);
        $projects = collect($current['content']['projects'] ?? [])->keyBy('item.id');
        $projects->put($itemId, $entry);
        $snapshot['content']['projects'] = $projects->values()->all();
        $snapshot['hash'] = PortfolioReviewReadService::hashContent($snapshot['content']);
        if ($current && hash_equals($current['hash'], $snapshot['hash'])) {
            return;
        }
        $this->saveOwnerPublication($owner, $snapshot);
    }

    /** Account edits update the existing publication without publishing other pending portfolio changes. */
    public function updatePublishedIdentity(User $owner): void
    {
        $fields = ['name', 'name_ar', 'name_en', 'portfolio_headline', 'profile_image'];
        if (! $owner->portfolio_slug || ! $owner->wasChanged($fields)) {
            return;
        }
        $publication = $this->reviews->publication($owner);
        if (! is_array($publication['content']['profile'] ?? null)) {
            return;
        }

        $changed = array_intersect_key($owner->getChanges(), array_flip($fields));
        if ($owner->wasChanged('name')) {
            $changed += $owner->only(['name_ar', 'name_en']);
        }
        $content = $publication['content'];
        $content['profile'] = array_replace($content['profile'], $changed);
        if ($owner->wasChanged('profile_image')) {
            $content['profile_image_url'] = $owner->profile_image_url;
        }
        $hash = PortfolioReviewReadService::hashContent($content);
        if (! hash_equals($publication['hash'], $hash)) {
            $this->saveOwnerPublication($owner, ['content' => $content, 'hash' => $hash, 'revision' => (int) $owner->portfolio_sharing_revision]);
        }
    }

    /** Saving public details must never pick up media from another unfinished upload. */
    public function updateDetails(User $owner, ?int $itemId = null): void
    {
        $publication = $this->reviews->publication($owner);
        if (! $publication) {
            return;
        }
        $snapshot = $this->reviews->snapshot($owner, $itemId ?? 0);
        $projects = collect($publication['content']['projects'])->keyBy('item.id');
        if ($itemId !== null) {
            $existing = $projects->get($itemId);
            $entry = $snapshot['content']['projects'][0] ?? null;
            if (! $existing || ! $entry) {
                return;
            }
            $projects->put($itemId, [...$existing, 'item' => $entry['item']]);
        }
        $snapshot['content']['projects'] = $projects->values()->all();
        $snapshot['hash'] = PortfolioReviewReadService::hashContent($snapshot['content']);
        if (! hash_equals($publication['hash'], $snapshot['hash'])) {
            $this->saveOwnerPublication($owner, $snapshot);
        }
    }

    private function saveOwnerPublication(User $owner, array $snapshot): void
    {
        $this->publish((int) $owner->id, $snapshot, null);
        $owner->forceFill([
            'portfolio_sharing_status' => 'approved',
            'portfolio_approved_hash' => $snapshot['hash'],
            'portfolio_sharing_rejection_reason' => null,
            'portfolio_reviewed_by' => null,
        ])->save();
    }

    /**
     * Staff decision on a public-portfolio report: suspend or restore the
     * owner's public link. Setting the current state again is a no-op, so a
     * double submit records one case event.
     */
    public function setSharingSuspended(FeedbackReport $report, int $actorId, bool $suspend): void
    {
        DB::transaction(function () use ($report, $actorId, $suspend): void {
            $owner = User::query()->lockForUpdate()->findOrFail($report->context['portfolio_owner_id'] ?? null);
            if ((bool) $owner->portfolio_sharing_suspended_at === $suspend) {
                return;
            }
            $owner->forceFill(['portfolio_sharing_suspended_at' => $suspend ? now() : null])->save();
            $this->cases->event($report, $actorId, $suspend ? 'portfolio_sharing_suspended' : 'portfolio_sharing_restored');
        });
    }

    private function publish(int $userId, array $snapshot, ?int $approvedBy): void
    {
        PortfolioPublication::query()->updateOrCreate(['user_id' => $userId], [
            'revision' => (int) $snapshot['revision'],
            'content_hash' => $snapshot['hash'],
            'content' => json_encode($snapshot['content'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'approved_by' => $approvedBy,
            'published_at' => now(),
        ]);
    }
}
