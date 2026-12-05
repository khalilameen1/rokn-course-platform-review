<?php

declare(strict_types=1);

namespace App\Support;

final class ProjectReviewFeedback
{
    public const MAX_LENGTH = 2000;

    public static function minimumLength(bool $passed): int
    {
        return $passed ? 0 : 3;
    }

    public static function rules(bool $passed): array
    {
        $minimum = self::minimumLength($passed);

        return $minimum > 0
            ? ['required', 'string', 'min:'.$minimum, 'max:'.self::MAX_LENGTH]
            : ['nullable', 'string', 'max:'.self::MAX_LENGTH];
    }
}
