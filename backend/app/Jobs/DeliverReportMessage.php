<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\SupportCaseMessage;
use App\Services\ChatwootReports;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class DeliverReportMessage implements ShouldQueue
{
    use Queueable;

    public int $tries = 8;

    public int $timeout = 150;

    public function __construct(public readonly int $messageId)
    {
        $this->onQueue('operations')->afterCommit();
        if (config('queue.default') === 'sync') {
            $this->onConnection('database');
        }
    }

    public function backoff(): array
    {
        return [10, 30, 120, 300, 900, 3600];
    }

    public function handle(ChatwootReports $reports): void
    {
        $message = SupportCaseMessage::find($this->messageId);
        if ($message && ! $message->chatwoot_message_id && $message->report?->user) {
            $reports->deliver($message);
        }
    }
}
