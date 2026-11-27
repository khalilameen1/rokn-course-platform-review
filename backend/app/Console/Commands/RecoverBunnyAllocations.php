<?php

declare(strict_types=1);

namespace App\Console\Commands;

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

        BunnyDirectUpload::query()
            ->where('status', 'allocating')
            ->whereNull('video_guid')
            ->where('updated_at', '<=', now()->subMinutes(5))
            ->orderBy('id')->limit($limit)->get()
            ->each(function (BunnyDirectUpload $upload) use ($bunny, $mediaRegistry): void {
                $this->recover(
                    $bunny,
                    $mediaRegistry,
                    '[rokn:'.strtolower((string) $upload->idempotency_key).']',
                    function (string $guid) use ($upload): void {
                        $upload->forceFill([
                            'video_guid' => $guid,
                            'status' => 'failed',
                            'allocation_token' => null,
                        ])->save();
                    }
                );
            });
        BunnyDirectUpload::query()
            ->where('status', 'allocating')
            ->whereNotNull('video_guid')
            ->where('updated_at', '<=', now()->subMinutes(5))
            ->orderBy('id')->limit($limit)->get()
            ->each(function (BunnyDirectUpload $upload) use ($mediaRegistry): void {
                $candidate = $mediaRegistry->queueVideoCleanup(
                    (string) $upload->video_guid,
                    null,
                    'interrupted_direct_upload_allocation',
                    1,
                    false
                );
                if (! $candidate) {
                    throw new \RuntimeException('Unable to persist recovered allocation.');
                }
                $upload->forceFill(['status' => 'failed', 'allocation_token' => null])->save();
            });

        PortfolioVideoUpload::query()
            ->where('status', 'allocating')
            ->whereNull('video_guid')
            ->whereNotExists(fn ($query) => $query->from('bunny_video_allocation_intents')
                ->whereColumn('bunny_video_allocation_intents.marker', 'portfolio_video_uploads.allocation_token'))
            ->where('updated_at', '<=', now()->subMinutes(5))
            ->orderBy('id')->limit($limit)->get()
            ->each(function (PortfolioVideoUpload $upload) use ($bunny, $mediaRegistry): void {
                $this->recover(
                    $bunny,
                    $mediaRegistry,
                    '[rokn-portfolio:'.strtolower((string) $upload->idempotency_key).']',
                    function (string $guid) use ($upload): void {
                        $upload->forceFill([
                            'video_guid' => $guid,
                            'status' => 'failed',
                            'allocation_token' => null,
                        ])->save();
                    }
                );
            });
        PortfolioVideoUpload::query()
            ->where('status', 'allocating')
            ->whereNotNull('video_guid')
            ->where('updated_at', '<=', now()->subMinutes(5))
            ->orderBy('id')->limit($limit)->get()
            ->each(function (PortfolioVideoUpload $upload) use ($mediaRegistry): void {
                $candidate = $mediaRegistry->queueVideoCleanup(
                    (string) $upload->video_guid,
                    null,
                    'interrupted_portfolio_upload_allocation',
                    1,
                    false
                );
                if (! $candidate) {
                    throw new \RuntimeException('Unable to persist recovered allocation.');
                }
                $upload->forceFill(['status' => 'failed', 'allocation_token' => null])->save();
            });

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

    private function recover(BunnyService $bunny, BunnyMediaRegistry $mediaRegistry, string $marker, callable $commit): void
    {
        foreach ($bunny->findVideoGuidsByTitleMarker($marker) as $guid) {
            $candidate = $mediaRegistry->queueVideoCleanup(
                $guid,
                null,
                'interrupted_allocation',
                1,
                false
            );
            if (! $candidate) {
                throw new \RuntimeException('Unable to persist recovered allocation.');
            }
            $commit($guid);
        }
    }
}
