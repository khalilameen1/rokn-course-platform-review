<?php

declare(strict_types=1);

namespace App\Support;

final class WorkerQueues
{
    public const REQUIRED = ['default', 'notifications', 'ai-chat', 'ai-feedback', 'media', 'operations', 'webhooks'];
}
