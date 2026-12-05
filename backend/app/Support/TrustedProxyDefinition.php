<?php

declare(strict_types=1);

namespace App\Support;

final class TrustedProxyDefinition
{
    public static function usesDynamicEdge(array $proxies): bool
    {
        return $proxies === ['*'] && (bool) config('trusted_proxies.allow_dynamic_edge', false);
    }

    public static function accepts(string $proxy): bool
    {
        $proxy = trim($proxy);
        if ($proxy === '' || in_array($proxy, ['*', '0.0.0.0/0', '::/0'], true)) {
            return false;
        }
        if (! str_contains($proxy, '/')) {
            return filter_var($proxy, FILTER_VALIDATE_IP) !== false;
        }

        [$network, $prefix] = array_pad(explode('/', $proxy, 2), 2, null);
        if (filter_var($network, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return ctype_digit((string) $prefix) && (int) $prefix >= 8 && (int) $prefix <= 32;
        }
        if (filter_var($network, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            return ctype_digit((string) $prefix) && (int) $prefix >= 32 && (int) $prefix <= 128;
        }

        return false;
    }
}
