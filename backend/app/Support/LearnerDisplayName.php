<?php

declare(strict_types=1);

namespace App\Support;

final class LearnerDisplayName
{
    /** @return array{name?:string,name_ar?:null,name_en?:null} */
    public static function changes(string $submitted, ?string $current): array
    {
        // A chosen name replaces localized aliases in every learner editor.
        return $submitted === $current ? [] : [
            'name' => $submitted, 'name_ar' => null, 'name_en' => null,
        ];
    }

    /** An unchanged name from an older account must not block an unrelated profile edit. */
    public static function maxLength(mixed $submitted, ?string $current = null): int
    {
        $limit = (int) config('learner_contracts.learner_name.max_length');

        return $current !== null && $submitted === $current ? max($limit, mb_strlen($current)) : $limit;
    }
}
