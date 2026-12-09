<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\DeviceLoginService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

final class PurgeExpiredApiTokens implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public int $timeout = 300;

    public array $backoff = [60, 300];

    public function __construct()
    {
        $this->onQueue((string) config('queue.channels.operations', 'operations'));
    }

    public function handle(DeviceLoginService $devices): void
    {
        $devices->purgeExpiredSessions();
    }
}
