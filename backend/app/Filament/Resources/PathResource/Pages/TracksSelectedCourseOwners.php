<?php

namespace App\Filament\Resources\PathResource\Pages;

use App\Services\AdminPathReadService;
use Livewire\Attributes\Locked;

trait TracksSelectedCourseOwners
{
    /** @var array<int, int|null> */
    #[Locked]
    public array $selectedCourseOwners = [];

    public function rememberCourseOwners(array $selected): void
    {
        $retained = array_intersect_key($this->selectedCourseOwners, array_flip($selected));
        $newIds = array_diff($selected, array_keys($retained));
        if ($newIds !== []) {
            $retained += app(AdminPathReadService::class)->courses()->whereKey($newIds)->pluck('path_id', 'id')->all();
        }
        $this->selectedCourseOwners = $retained;
    }
}
