<?php

declare(strict_types=1);

namespace App\Support;

final class ProductionHost
{
    public static function bare(string $hostname): bool
    {
        $hostname = strtolower(trim($hostname));

        return $hostname !== ''
            && ! str_contains($hostname, ':')
            && ! str_contains($hostname, '/')
            && ! str_contains($hostname, '@')
            && self::publicHost($hostname);
    }

    public static function publicHost(string $host): bool
    {
        $host = strtolower(trim($host));
        if ($host === '' || str_contains($host, ':') || ! str_contains($host, '.')) {
            return false;
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return filter_var(
                $host,
                FILTER_VALIDATE_IP,
                FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
            ) !== false;
        }

        if (filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
            return false;
        }

        foreach (['.localhost', '.local', '.test', '.example', '.invalid'] as $suffix) {
            if (str_ends_with($host, $suffix)) {
                return false;
            }
        }

        return ! in_array($host, [
            'localhost',
            'example.com',
            'example.net',
            'example.org',
        ], true);
    }
}
