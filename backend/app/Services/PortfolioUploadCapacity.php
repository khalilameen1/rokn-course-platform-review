<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\PortfolioItem;
use App\Models\PortfolioVideoUpload;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

final class PortfolioUploadCapacity
{
    public function assertCanAttach(PortfolioItem $item): void
    {
        $this->assertSpace($item->mediaFiles()->count());
    }

    public function assertCanReserve(PortfolioItem $item, ?PortfolioVideoUpload $ownReservation = null): void
    {
        $this->assertSpace($item->mediaFiles()->count() + $this->reservations($item, $ownReservation)->count());
    }

    public function assertUnreservedContent(PortfolioItem $item, string $sha256, ?PortfolioVideoUpload $ownReservation = null): void
    {
        if ($this->reservations($item, $ownReservation)->where('content_sha256', $sha256)->exists()) {
            throw ValidationException::withMessages(['file' => 'هذا الملف قيد الرفع بالفعل']);
        }
    }

    /** @return Builder<PortfolioVideoUpload> */
    private function reservations(PortfolioItem $item, ?PortfolioVideoUpload $ownReservation): Builder
    {
        return PortfolioVideoUpload::query()->reservingSpaceFor((int) $item->id)
            ->when($ownReservation, fn (Builder $query) => $query->where('id', '!=', $ownReservation->id));
    }

    private function assertSpace(int $occupied): void
    {
        // expected_media_count describes a batch, not the project's total capacity.
        if ($occupied >= (int) config('learner_contracts.portfolio_media_limits.per_item')) {
            throw ValidationException::withMessages(['file' => 'اكتمل عدد ملفات هذا المشروع']);
        }
    }
}
