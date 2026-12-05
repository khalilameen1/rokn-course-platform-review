<?php

declare(strict_types=1);

namespace App\Support;

final class CourseCompensationInput
{
    public const MAX_COINS = 100000000;
    public const MIN_NOTE_LENGTH = 8;
    public const MAX_NOTE_LENGTH = 1000;

    public static function rules(): array
    {
        return [
            'amount' => ['required', 'integer', 'min:1', 'max:'.self::MAX_COINS],
            'note' => ['required', 'string', 'min:'.self::MIN_NOTE_LENGTH, 'max:'.self::MAX_NOTE_LENGTH],
        ];
    }
}
