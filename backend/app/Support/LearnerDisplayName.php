<?php

declare(strict_types=1);

namespace App\Support;

final class LearnerDisplayName
{
    /** An unchanged name from an older account must not block an unrelated profile edit. */
    public static function maxLength(mixed $submitted, ?string $current = null): int
    {
        $limit = (int) config('learner_contracts.learner_name.max_length');

        return $current !== null && $submitted === $current ? max($limit, mb_strlen($current)) : $limit;
    }
}
