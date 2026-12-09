<?php

declare(strict_types=1);

namespace App\Support;

final class SocialEndpoint
{
    public static function isPublicApi(string $url): bool
    {
        $endpoint = self::parse($url);

        return $endpoint !== null
            && ProductionHost::publicHost($endpoint['host'])
            && rtrim($endpoint['path'], '/') === '/api/v1';
    }

    /** @return array{host: string, path: string}|null */
    public static function parse(mixed $value): ?array
    {
        $url = is_string($value) ? trim($value) : '';
        if (filter_var($url, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        $parts = parse_url($url);
        if (! is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https'
            || empty($parts['host']) || array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($parts))) {
            return null;
        }

        return ['host' => $parts['host'], 'path' => $parts['path'] ?? ''];
    }
}
