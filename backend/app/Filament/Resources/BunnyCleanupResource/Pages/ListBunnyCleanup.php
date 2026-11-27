<?php

declare(strict_types=1);

namespace App\Filament\Resources\BunnyCleanupResource\Pages;

use App\Filament\Resources\BunnyCleanupResource;
use App\Models\BunnyVideoCleanupCandidate;
use App\Services\AdminBunnyCleanupReviewService;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Exceptions\Halt;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

final class ListBunnyCleanup extends ListRecords
{
    protected static string $resource = BunnyCleanupResource::class;

    #[Locked]
    public array $reviewVersions = [];

    #[Locked]
    public bool $batchReview = false;

    public function rememberSelection(Collection $records, bool $batch): void
    {
        $this->reviewVersions = $records->mapWithKeys(
            fn (BunnyVideoCleanupCandidate $candidate): array => [$candidate->getKey() => AdminBunnyCleanupReviewService::reviewVersion($candidate)]
        )->all();
        $this->batchReview = $batch;
    }

    public function approveSelection(bool $batch): void
    {
        abort_unless($this->batchReview === $batch && $this->reviewVersions !== [], 409);
        try {
            BunnyCleanupResource::approve(array_keys($this->reviewVersions), $batch, $this->reviewVersions);
        } catch (ValidationException $exception) {
            Notification::make()->title(collect($exception->errors())->flatten()->first())->warning()->send();

            throw new Halt;
        }
    }

    public function getSubheading(): string
    {
        return 'الاعتماد لا يحذف الملف الآن — العامل يلتزم بفترة الاحتفاظ ويعيد فحص الارتباط بالمحتوى';
    }
}
