<?php

declare(strict_types=1);

namespace App\Support;

enum ArtworkUpload: int
{
    case BrandMark = 1524;
    case HomeBackground = 2048;
    case RewardArtwork = 4096;

    private function formats(): array
    {
        return $this === self::RewardArtwork ? ['png', 'webp'] : ['jpeg', 'png', 'webp'];
    }

    public function mimeTypes(): array
    {
        return array_map(fn (string $format): string => 'image/'.$format, $this->formats());
    }

    public function imageRules(): array
    {
        return $this === self::RewardArtwork
            ? ['image', 'dimensions:max_width=4096,max_height=4096']
            : ['image'];
    }

    public function requestRules(): array
    {
        return ['nullable', ...$this->imageRules(), 'mimes:'.implode(',', $this->formats()), 'max:'.$this->value];
    }
}
