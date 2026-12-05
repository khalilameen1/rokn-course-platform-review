<?php

declare(strict_types=1);

namespace App\Support;

final class EditorialImageUpload
{
    public const MAX_KILOBYTES = 4096;

    private const FORMATS = ['jpeg', 'png', 'webp'];

    public static function mimeTypes(): array
    {
        return array_map(fn (string $format): string => 'image/'.$format, self::FORMATS);
    }

    public static function requestRules(): array
    {
        return ['nullable', 'image', 'mimes:'.implode(',', self::FORMATS), 'max:'.self::MAX_KILOBYTES];
    }
}
