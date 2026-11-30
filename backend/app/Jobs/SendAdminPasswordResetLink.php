<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\AdminPasswordService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

final class SendAdminPasswordResetLink implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable, Queueable;

    public int $tries = 3;

    public function __construct(private readonly string $email)
    {
        $this->onQueue((string) config('queue.channels.operations'));
    }

    public function backoff(): int
    {
        // A failed mail attempt can already have created a throttled broker token.
        return 1 + (int) config('auth.passwords.'.config('auth.defaults.passwords').'.throttle');
    }

    public function handle(AdminPasswordService $passwords): void
    {
        $passwords->sendResetLink($this->email);
    }
}
