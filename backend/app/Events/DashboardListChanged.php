<?php

declare(strict_types=1);

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Support\Facades\DB;

final class DashboardListChanged implements ShouldBroadcast
{
    public function __construct(private readonly string $list) {}

    public static function notify(string $list): void
    {
        if (config('broadcasting.default') === 'pusher') {
            DB::afterCommit(static fn () => rescue(static fn () => event(new self($list))));
        }
    }

    public function broadcastQueue(): string
    {
        return 'operations';
    }

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel('dashboard.'.$this->list);
    }

    public function broadcastAs(): string
    {
        return 'list.changed';
    }

    public function broadcastWith(): array
    {
        return [];
    }
}
