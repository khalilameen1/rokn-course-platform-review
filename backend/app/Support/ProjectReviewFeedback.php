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
}
