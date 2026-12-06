<?php

declare(strict_types=1);

namespace App\Support;

final class AccountDeletionFields
{
    public const NAME_MAX_LENGTH = 120;

    public const EMAIL_MAX_LENGTH = 255;

    public const PHONE_MAX_LENGTH = 40;

    public const REASON_MAX_LENGTH = 1000;

    public static function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:'.self::NAME_MAX_LENGTH],
            'email' => ['required', 'email:rfc', 'max:'.self::EMAIL_MAX_LENGTH],
            'phone' => ['nullable', 'string', 'max:'.self::PHONE_MAX_LENGTH],
            'reason' => ['nullable', 'string', 'max:'.self::REASON_MAX_LENGTH],
            'confirm' => ['accepted'],
            // Intentionally invisible to humans. A value marks automated spam.
            'website' => ['nullable', 'string', 'max:0'],
        ];
    }
}
