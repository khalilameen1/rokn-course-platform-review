<?php

namespace App\Support;

use Illuminate\Support\Number;

final class FileSize
{
    public static function display(int $bytes): string
    {
        if ($bytes < 1024) {
            return $bytes.' bytes';
        }

        // Keep the download contract at exact powers of 1024 and cap the unit at GB.
        [$divisor, $unit] = match (true) {
            $bytes >= 1024 ** 3 => [1024 ** 3, 'GB'],
            $bytes >= 1024 ** 2 => [1024 ** 2, 'MB'],
            default => [1024, 'KB'],
        };

        return Number::format(round($bytes / $divisor, 2), precision: 2, locale: 'en_US').' '.$unit;
    }
}
