<?php

declare(strict_types=1);

namespace App\Support;

final class ClientDiagnostics
{
    public const NETWORK_TYPES = ['wifi', 'cellular', 'ethernet', 'offline', 'unknown'];

    public const DEVICE_TIERS = ['low', 'mid', 'high', 'unknown'];
}
