<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\ChatwootSupport;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class EraseChatwootContact implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    public int $tries = 4;
    public int $uniqueFor = 3600;

    public function __construct(public readonly int $userId)
    {
        $this->onQueue('operations');
    }

    public function uniqueId(): string
    {
        return (string) $this->userId;
    }

    public function backoff(): array
    {
        return [30, 120, 600];
    }

    public function handle(ChatwootSupport $support): void
    {
        $support->eraseDeletedContact($this->userId);
    }
}
