<?php

declare(strict_types=1);

namespace App\Support;

final class CourseBadge
{
    public const TONES = ['blue' => 'أزرق', 'green' => 'أخضر', 'gold' => 'ذهبي', 'neutral' => 'محايد'];

    public const DEFAULT_TONE = 'blue';

    public static function tone(?string $value): string
    {
        return $value !== null && isset(self::TONES[$value]) ? $value : self::DEFAULT_TONE;
    }
}
