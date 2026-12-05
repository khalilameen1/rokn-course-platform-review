<?php

declare(strict_types=1);

namespace App\Support;

final class NotificationImage
{
    public static function url(mixed $value): ?string
    {
        $image = trim((string) $value);
        if ($image === '') {
            return null;
        }
        if (filter_var($image, FILTER_VALIDATE_URL)) {
            return str_starts_with(strtolower($image), 'https://') ? $image : null;
        }

        $base = rtrim((string) config('app.url'), '/');

        return str_starts_with(strtolower($base), 'https://')
            ? $base.'/'.ltrim($image, '/')
            : null;
    }
}
