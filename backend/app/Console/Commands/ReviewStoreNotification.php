<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\AdminAuditLog;
use App\Models\StoreNotificationEvent;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ReviewStoreNotification extends Command
{
    protected $signature = 'store:review-notification {provider} {event} {--note= : Provider reference or outcome}';
    protected $description = 'Acknowledge a store notification after checking the provider without settling or discarding its receipt';

    public function handle(): int
    {
        $note = trim((string) $this->option('note'));
        if ($note === '' || mb_strlen($note) > 500) {
            $this->error('Supply a review note of up to 500 characters.');

            return self::FAILURE;
        }
        $saved = DB::transaction(function () use ($note): bool {
            $event = StoreNotificationEvent::query()->needsAttention()
                ->where('provider', $this->argument('provider'))->where('event_id', $this->argument('event'))->lockForUpdate()->first();
            if (! $event) {
                return false;
            }
            $payload = $event->payload ?? [];
            $payload['operator_review'] = ['note' => $note, 'at' => now()->toIso8601String()];
            $event->forceFill(['payload' => $payload])->save();
            AdminAuditLog::record(null, 'console.store.review-notification', 'artisan store:review-notification', [
                'request_id' => 'console-'.Str::uuid(), 'actor_role' => 'console', 'http_method' => 'CLI',
                'route_parameters' => ['notification' => (string) $event->id], 'request_fields' => [],
                'response_status' => 200,
            ]);

            return true;
        }, 3);
        if (! $saved) {
            $this->error('No open review for this event.');

            return self::FAILURE;
        }
        $this->info('Review recorded. The store can still redeliver the notification.');

        return self::SUCCESS;
    }
}
