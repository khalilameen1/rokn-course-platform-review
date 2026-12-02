<?php

declare(strict_types=1);

namespace App\Support;

use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;

final class PhoneNumber
{
    public static function e164(string $value, bool $allowEgyptianLocal = false): ?string
    {
        $value = trim($value);
        if (! preg_match('/^\+?[\p{Nd}\s().-]+$/u', $value)) {
            return null;
        }
        $digits = PhoneNumberUtil::normalizeDigitsOnly($value);
        $national = $allowEgyptianLocal && ! str_starts_with($value, '+')
            && str_starts_with($digits, '0') && ! str_starts_with($digits, '00');
        $util = PhoneNumberUtil::getInstance();
        try {
            $number = $util->parse($national ? $digits : '+'.preg_replace('/^00/', '', $digits), $national ? 'EG' : null);
        } catch (NumberParseException) {
            return null;
        }

        return $util->isValidNumber($number) ? $util->format($number, PhoneNumberFormat::E164) : null;
    }
}
