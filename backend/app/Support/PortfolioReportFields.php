<?php

declare(strict_types=1);

namespace App\Support;

final class PortfolioReportFields
{
    public const MIN_MESSAGE_LENGTH = 5;

    public const MAX_MESSAGE_LENGTH = 2000;

    public const MAX_EMAIL_LENGTH = 255;

    public static function rules(): array
    {
        return [
            'message' => ['required', 'string', 'min:'.self::MIN_MESSAGE_LENGTH, 'max:'.self::MAX_MESSAGE_LENGTH],
            'email' => ['nullable', 'email', 'max:'.self::MAX_EMAIL_LENGTH],
        ];
    }
}
