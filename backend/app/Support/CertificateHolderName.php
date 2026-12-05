<?php

declare(strict_types=1);

namespace App\Support;

final class CertificateHolderName
{
    public static function maximumLength(): int
    {
        return (int) config('learner_contracts.certificate_holder_name.max_length');
    }

    public static function fromInput(?string $input): ?string
    {
        $name = UnicodeText::clean($input, false);
        $parts = preg_split('/\s+/u', $name, -1, PREG_SPLIT_NO_EMPTY);
        if (! $parts || count($parts) < 3 || mb_strlen($name) > self::maximumLength()) {
            return null;
        }

        foreach ($parts as $part) {
            if (! preg_match('/\A(?:(?=\p{L})\p{Arabic}\p{M}*)+\z/u', str_replace('ـ', '', $part))) {
                return null;
            }
        }

        return implode(' ', $parts);
    }
}
