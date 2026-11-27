<?php

declare(strict_types=1);

namespace App\Support;

final class AndroidPackageName
{
    public static function isValid(string $package): bool
    {
        return preg_match('/\A[A-Za-z][A-Za-z0-9_]*(?:\.[A-Za-z][A-Za-z0-9_]*)+\z/', $package) === 1;
    }
}
