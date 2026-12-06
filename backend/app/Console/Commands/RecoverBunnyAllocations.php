<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Support\Facades\Cache;
use Illuminate\Database\Eloquent\Builder;
use App\Models\BunnyDirectUpload;
use App\Models\BunnyVideoAllocationIntent;
use App\Models\BunnyVideoCleanupCandidate;
use App\Models\PortfolioVideoUpload;
use App\Services\BunnyMediaRegistry;
use App\Services\BunnyService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class RecoverBunnyAllocations extends Command
{
    protected $signature = 'bunny:recover-allocations {--limit=100}';

    protected $description = 'Reconcile provider allocations interrupted before their GUID was persisted';

    public function handle(BunnyService $bunny, BunnyMediaRegistry $mediaRegistry): int
    {
        $limit = max(1, min(500, (int) $this->option('limit')));
        BunnyVideoAllocationIntent::query()
            ->where('status', 'allocating')
            ->where('updated_at', '<=', now()->subMinutes(5))
            ->orderBy('updated_at')->orderBy('id')->limit($limit)->get()
            ->each(function (BunnyVideoAllocationIntent $intent) use ($bunny, $mediaRegistry): void {
                $this->recoverPersistedIntent($intent, $bunny, $mediaRegistry);
            });

        foreach ([BunnyDirectUpload::class, PortfolioVideoUpload::class] as $model) {
            $portfolio = $model === PortfolioVideoUpload::class;
            $stale = $model::query()->where('status', 'allocating')
                ->where('updated_at', '<=', now()->subMinutes(5));
            $unassigned = (clone $stale)->whereNull('video_guid');
            if ($portfolio) {
                $unassigned->whereNotExists(fn ($query) => $query->from('bunny_video_allocation_intents')
                    ->whereColumn('bunny_video_allocation_intents.marker', 'portfolio_video_uploads.allocation_token'));
            }
            // A provider lookup may stay empty across sweeps. Advance the scan independently
            // of updated_at, which also determines when the owner can reclaim their upload.
            $cursorKey = 'bunny:allocation-scan:'.$unassigned->getModel()->getTable();
            $after = (int) Cache::get($cursorKey, 0);
            $batch = (clone $unassigned)->where('id', '>', $after)->orderBy('id')->limit($limit)->get();
            if ($batch->isEmpty() && $after > 0) {
                $batch = (clone $unassigned)->orderBy('id')->limit($limit)->get();
            }
            foreach ($batch as $upload) {
                $prefix = $portfolio ? 'rokn-portfolio' : 'rokn';
                $marker = '['.$prefix.':'.strtolower((string) $upload->idempotency_key).']';
                $guids = $bunny->findVideoGuidsByTitleMarker($marker);
                $this->retireUpload($unassigned, $upload, $guids, 'interrupted_allocation', $mediaRegistry);
            }

            if ($batch->isNotEmpty()) {
                Cache::put($cursorKey, $batch->last()->getKey(), now()->addDay());
            }

            $assigned = (clone $stale)->whereNotNull('video_guid');
            $reason = $portfolio ? 'interrupted_portfolio_upload_allocation' : 'interrupted_direct_upload_allocation';
            foreach ($assigned->orderBy('id')->limit($limit)->get() as $upload) {
                $this->retireUpload($assigned, $upload, [$upload->video_guid], $reason, $mediaRegistry);
            }
        }

        BunnyVideoAllocationIntent::query()
            ->whereIn('status', ['uploaded', 'recovered', 'failed'])
            ->where('updated_at', '<=', now()->subDays(7))
            ->delete();

        return self::SUCCESS;
    }

    private function recoverPersistedIntent(
        BunnyVideoAllocationIntent $intent,
        BunnyService $bunny,
        BunnyMediaRegistry $mediaRegistry,
    ): void {
        $observedGuids = $intent->video_guid
            ? [(string) $intent->video_guid]
            : $bunny->findVideoGuidsByTitleMarker($intent->providerMarker());

        DB::transaction(function () use ($intent, $observedGuids, $mediaRegistry): void {
            $current = BunnyVideoAllocationIntent::query()
                ->whereKey($intent->id)
                ->where('status', 'allocating')
                ->where('updated_at', '<=', now()->subMinutes(5))
                ->lockForUpdate()
                ->first();
            if (! $current) {
                return;
            }

            $guids = $current->video_guid ? [(string) $current->video_guid] : $observedGuids;
            if ($guids === []) {
                // An empty lookup can also be a provider failure. Keep the
                // intent and let other abandoned allocations be tried first.
                $current->touch();

                return;
            }
            $legacy = $current->context === BunnyVideoAllocationIntent::LEGACY_PORTFOLIO_CLEANUP;
            foreach ($guids as $guid) {
                $existing = BunnyVideoCleanupCandidate::query()
                    ->where('video_guid', $guid)->lockForUpdate()->first();
                if (! $existing && ! $mediaRegistry->queueVideoCleanup(
                    $guid, null, 'interrupted_allocation', 1, $legacy
                )) {
                    throw new \RuntimeException('Unable to persist recovered allocation.');
                }
            }
            $current->forceFill(['video_guid' => $guids[0], 'status' => 'recovered'])->save();
        }, 3);
    }

    /** @param list<string> $guids */
    private function retireUpload(
        Builder $stale,
        BunnyDirectUpload|PortfolioVideoUpload $upload,
        array $guids,
        string $reason,
        BunnyMediaRegistry $mediaRegistry,
    ): void {
        if ($guids === []) {
            return;
        }

        DB::transaction(function () use ($stale, $upload, $guids, $reason, $mediaRegistry): void {
            $retired = (clone $stale)->whereKey($upload->id)
                ->where('updated_at', $upload->updated_at)
                ->where('allocation_token', $upload->allocation_token)
                ->where('video_guid', $upload->video_guid)
                ->update(['video_guid' => end($guids), 'status' => 'failed', 'allocation_token' => null]);
            if ($retired !== 1) {
                return;
            }

            foreach ($guids as $guid) {
                if (! $mediaRegistry->queueVideoCleanup($guid, null, $reason, 1, false)) {
                    throw new \RuntimeException('Unable to persist recovered allocation.');
                }
            }
        }, 3);
    }
}
