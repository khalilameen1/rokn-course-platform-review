<?php

declare(strict_types=1);

namespace App\Support;

final class NotificationDeliveryKey
{
    public static function normalize(string $key): string
    {
        $key = trim($key);

        return strlen($key) <= 64 ? $key : hash('sha256', $key);
    }
}
