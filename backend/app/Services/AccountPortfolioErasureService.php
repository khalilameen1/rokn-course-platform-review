<?php

declare(strict_types=1);

namespace App\Services;

use App\Jobs\CleanupDeletedAccountPortfolioMedia;
use App\Models\BunnyVideoCleanupCandidate;
use App\Models\PortfolioVideoUpload;
use App\Support\DurableJobDispatch;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LogicException;
use RuntimeException;
use Throwable;

/** Owns private portfolio erasure and the durable references for remote cleanup. */
final class AccountPortfolioErasureService
{
    public function __construct(private readonly BunnyMediaRegistry $mediaRegistry) {}

    /**
     * The account owner holds the learner lock and erases identity in this
     * transaction. No remote bytes may be removed before it commits.
     */
    public function eraseWithinDeletion(int $userId): bool
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Portfolio erasure must share the account-deletion transaction.');
        }

        $unresolvedAllocations = $this->mediaRegistry->retainUnresolvedPortfolioAllocations($userId);
        $unattachedVideoCleanupPending = $this->retireUnattachedVideos($userId);
        $remotePortfolioCleanupPending = false;
        DB::table('portfolio_publications')->where('user_id', $userId)->delete();
        $portfolioItemIds = DB::table('portfolio_items')->where('user_id', $userId)->pluck('id');
        if ($portfolioItemIds->isNotEmpty()) {
            $itemsWithMedia = DB::table('portfolio_media')
                ->whereIn('portfolio_item_id', $portfolioItemIds)
                ->distinct()
                ->pluck('portfolio_item_id');
            $emptyItemIds = $portfolioItemIds->diff($itemsWithMedia);
            if ($emptyItemIds->isNotEmpty()) {
                DB::table('portfolio_items')->whereIn('id', $emptyItemIds)->delete();
            }
            // Keep remote references private until retryable cleanup succeeds.
            $remotePortfolioCleanupPending = $itemsWithMedia->isNotEmpty();
            DB::table('portfolio_media')
                ->whereIn('portfolio_item_id', $itemsWithMedia)
                ->update(['caption' => null, 'updated_at' => now()]);
            DB::table('portfolio_items')
                ->where('user_id', $userId)
                ->whereIn('id', $itemsWithMedia)
                ->update([
                    'title' => null,
                    'description' => null,
                    'slug' => null,
                    'role' => null,
                    'tools' => null,
                    'external_url' => null,
                    'is_public' => false,
                    'is_featured' => false,
                    'updated_at' => now(),
                ]);
        }

        if ($remotePortfolioCleanupPending) {
            DB::afterCommit(static function () use ($userId): void {
                try {
                    DurableJobDispatch::now(new CleanupDeletedAccountPortfolioMedia($userId));
                } catch (Throwable $exception) {
                    // These private rows are the durable recovery ledger used
                    // by privacy:cleanup-portfolio-media when the queue returns.
                    Log::warning('Unable to dispatch deleted portfolio cleanup.', [
                        'deleted_user_id' => $userId,
                        'exception' => $exception::class,
                    ]);
                }
            });
        }

        return $remotePortfolioCleanupPending || $unattachedVideoCleanupPending || $unresolvedAllocations;
    }

    private function retireUnattachedVideos(int $userId): bool
    {
        // An empty portfolio item can cascade-delete its upload receipts.
        // Hand off any known provider object before deleting the item.
        $guids = PortfolioVideoUpload::query()
            ->where('user_id', $userId)
            ->where('status', '<>', 'attached')
            ->whereNotNull('video_guid')
            ->lockForUpdate()
            ->pluck('video_guid');

        $pending = false;
        foreach ($guids as $guid) {
            $candidate = BunnyVideoCleanupCandidate::query()
                ->where('video_guid', $guid)
                ->lockForUpdate()
                ->first();
            if ($candidate?->remote_deleted_at !== null) {
                continue;
            }

            $candidate ??= $this->mediaRegistry->queueVideoCleanup(
                (string) $guid, null, 'portfolio_account_deleted', 1, false
            );
            if (! $candidate) {
                throw new RuntimeException('Unable to retain unfinished portfolio video cleanup.');
            }
            // Release the remaining upload window without disturbing a
            // claimed deletion, retry delay, or existing review decision.
            if (! $candidate->requires_review && $candidate->reviewed_at !== null
                && $candidate->last_attempt_at === null && $candidate->eligible_after->isFuture()) {
                $candidate->forceFill(['eligible_after' => now()])->save();
            }
            $pending = true;
        }

        return $pending;
    }
}
