<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\PortfolioOperationException;
use App\Models\PortfolioDeletedUpload;
use App\Models\PortfolioItem;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class PortfolioMediaMutationService
{
    public function __construct(
        private BunnyMediaRegistry $mediaRegistry,
        private PortfolioMediaReadinessService $readiness
    ) {}

    public function deleteItem(User $user, int $itemId): bool
    {
        return DB::transaction(function () use ($user, $itemId): bool {
            $lockedUser = User::query()->whereKey($user->id)->lockForUpdate()->first();
            if (! $lockedUser) {
                return false;
            }
            $item = $lockedUser->portfolioItems()->lockForUpdate()->find($itemId);
            if (! $item) {
                return false;
            }

            $this->mediaRegistry->retainUnresolvedPortfolioAllocations((int) $lockedUser->id, $itemId);
            $item->forceFill(['is_public' => false, 'deletion_started_at' => now()])->save();
            foreach ($item->mediaFiles()->lockForUpdate()->get() as $media) {
                $media->forceFill([
                    'deletion_lease_id' => (string) Str::uuid(),
                    'deletion_started_at' => now(),
                ])->save();
                $this->queueCleanup($media, 'portfolio_item_deleted');
                $media->delete();
            }
            $item->delete();

            return true;
        }, 3);
    }

    public function deleteMedia(User $user, int $itemId, int $mediaId): bool
    {
        return DB::transaction(function () use ($user, $itemId, $mediaId): bool {
            $lockedUser = User::query()->whereKey($user->id)->lockForUpdate()->first();
            if (! $lockedUser) {
                return false;
            }
            $item = $lockedUser->portfolioItems()->lockForUpdate()->find($itemId);
            if (! $item || $item->deletion_started_at) {
                return false;
            }
            $media = $item->mediaFiles()->lockForUpdate()->find($mediaId);
            if (! $media) {
                return false;
            }

            if (Str::isUuid((string) $media->client_request_id)) {
                PortfolioDeletedUpload::query()->firstOrCreate([
                    'portfolio_item_id' => $item->id,
                    'client_request_id' => strtolower((string) $media->client_request_id),
                ]);
            }
            $media->forceFill([
                'deletion_lease_id' => (string) Str::uuid(),
                'deletion_started_at' => now(),
            ])->save();
            $this->queueCleanup($media, 'portfolio_media_deleted');
            $media->delete();
            if ((int) $item->cover_media_id === (int) $media->id) {
                $item->forceFill(['cover_media_id' => null]);
            }
            if (! $item->mediaFiles()->exists()) {
                $item->forceFill(['is_public' => false]);
            }
            $item->touch();

            return true;
        }, 3);
    }

    public function finalize(User $user, int $itemId, bool $publish = false): PortfolioItem
    {
        $item = $user->portfolioItems()
            ->available()
            ->with(['mediaFiles' => fn ($media) => $media->orderBy('id')])
            ->find($itemId);
        if (! $item) {
            throw (new ModelNotFoundException)->setModel(PortfolioItem::class, [$itemId]);
        }
        if ($item->mediaFiles->isEmpty()) {
            throw new PortfolioOperationException(PortfolioOperationException::INCOMPLETE_ITEM);
        }
        $videoMetadata = [];
        foreach ($item->mediaFiles as $media) {
            $presentation = $this->readiness->presentation($media, true);
            if ($media->file_type === 'video') {
                $videoMetadata[$media->id] = array_intersect_key($presentation, array_flip(['width', 'height', 'duration_seconds']));
            }
            if ($presentation['status'] !== 'ready') {
                throw new PortfolioOperationException(PortfolioOperationException::MEDIA_NOT_READY);
            }
        }
        $mediaFingerprint = $this->mediaFingerprint($item->mediaFiles);

        return DB::transaction(function () use ($user, $itemId, $videoMetadata, $mediaFingerprint, $publish): PortfolioItem {
            $lockedUser = User::query()->whereKey($user->id)->lockForUpdate()->first();
            if (! $lockedUser) {
                throw (new ModelNotFoundException)->setModel(User::class, [$user->id]);
            }
            $item = $lockedUser->portfolioItems()->lockForUpdate()->find($itemId);
            if (! $item || $item->deletion_started_at) {
                throw (new ModelNotFoundException)->setModel(PortfolioItem::class, [$itemId]);
            }
            $media = $item->mediaFiles()->orderBy('id')->lockForUpdate()->get();
            $uploadedCount = $media->count();
            if ($uploadedCount < 1) {
                throw new PortfolioOperationException(PortfolioOperationException::INCOMPLETE_ITEM);
            }
            if (! hash_equals($mediaFingerprint, $this->mediaFingerprint($media))) {
                throw new PortfolioOperationException(PortfolioOperationException::MEDIA_NOT_READY);
            }
            foreach ($media as $file) {
                $file->fill($videoMetadata[$file->id] ?? []);
                if ($file->isDirty()) {
                    $file->save();
                }
            }
            $item->forceFill([
                'expected_media_count' => $uploadedCount,
                'is_public' => true,
                'is_temporary_draft' => false,
            ])->save();

            if ($publish) {
                app(PortfolioModerationService::class)->publishItem($lockedUser, $itemId);
            }

            return $item->fresh(['mediaFiles', 'course'])->loadCount('mediaFiles');
        }, 3);
    }

    private function mediaFingerprint(iterable $media): string
    {
        $rows = [];
        foreach ($media as $file) {
            $rows[] = [
                (int) $file->id,
                (string) $file->file_type,
                (string) $file->file_path,
                (string) $file->content_sha256,
            ];
        }

        return hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
    }

    private function queueCleanup($media, string $reason): void
    {
        if ($media->file_type === 'video' && $media->file_path) {
            if (! $this->mediaRegistry->queueVideoCleanup($media->file_path, null, $reason, 1, false)) {
                throw new \RuntimeException('Unable to persist portfolio video cleanup.');
            }

            return;
        }
        if ($media->file_type === 'image') {
            foreach (array_unique(array_filter([$media->file_path, $media->thumbnail_path])) as $path) {
                if (! $this->mediaRegistry->queueStorageCleanup($path, $reason)) {
                    throw new \RuntimeException('Unable to persist portfolio image cleanup.');
                }
            }
        }
    }
}
