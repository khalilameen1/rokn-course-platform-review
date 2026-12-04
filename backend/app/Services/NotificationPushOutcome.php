<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\NotificationPushDelivery;
use App\Models\StudentNotification;
use Illuminate\Support\Facades\DB;

final class NotificationPushOutcome
{
    public static function refresh(int $notificationId): void
    {
        DB::transaction(function () use ($notificationId): void {
            $notification = StudentNotification::query()->lockForUpdate()->find($notificationId);
            if (! $notification) {
                return;
            }

            $deliveries = $notification->pushDeliveries()->get();
            if ($deliveries->isEmpty()) {
                return;
            }
            $accepted = $deliveries->where('status', NotificationPushDelivery::STATUS_ACCEPTED);
            $active = $deliveries->whereIn('status', [
                NotificationPushDelivery::STATUS_PENDING,
                NotificationPushDelivery::STATUS_DISPATCHING,
                NotificationPushDelivery::STATUS_RETRYABLE,
            ]);
            $unknown = $deliveries->contains(
                fn ($delivery): bool => $delivery->status === NotificationPushDelivery::STATUS_UNKNOWN
            );
            $providerFailure = $deliveries->contains(fn ($delivery): bool => in_array($delivery->status, [
                NotificationPushDelivery::STATUS_FAILED,
                NotificationPushDelivery::STATUS_UNKNOWN,
            ], true));
            $superseded = $deliveries->contains(
                fn ($delivery): bool => $delivery->status === NotificationPushDelivery::STATUS_SUPERSEDED
            );
            $terminalFailure = $providerFailure || $superseded;
            $attemptedAt = $deliveries->pluck('attempted_at')->filter()->sort()->first();
            $acceptedAt = $accepted->pluck('accepted_at')->filter()->sort()->first();
            $terminal = $active->isEmpty();

            $notification->newQuery()->whereKey($notificationId)->update([
                'push_attempted_at' => $attemptedAt,
                'push_attempts' => $deliveries->sum('attempts'),
                'push_sent_at' => $acceptedAt,
                'push_failed_at' => $terminal && $terminalFailure ? now() : null,
                'push_failure_code' => $terminalFailure
                    ? ($unknown
                        ? 'delivery_unknown_after_worker_loss'
                        : ($accepted->isNotEmpty()
                            ? 'partial_delivery'
                            : ($providerFailure ? 'delivery_failed' : 'not_push_eligible')))
                    : null,
                'updated_at' => now(),
            ]);
        }, 3);
    }
}
