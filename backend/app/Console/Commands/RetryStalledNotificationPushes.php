<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\SendUserPushNotification;
use App\Models\NotificationPushDelivery;
use App\Models\StudentNotification;
use App\Services\NotificationDeliveryPolicy;
use App\Services\NotificationPushOutcome;
use App\Support\DurableJobDispatch;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

final class RetryStalledNotificationPushes extends Command
{
    protected $signature = 'notifications:retry-stalled {--limit=500}';

    protected $description = 'Dispatch untouched pushes and quarantine claims with an unknown provider outcome';

    public function handle(): int
    {
        $remaining = max(1, min(5000, (int) $this->option('limit')));

        return $this->handlePerDevice($remaining);
    }

    private function handlePerDevice(int $remaining): int
    {
        // Rows claimed before the per-device ledger existed have no token-level
        // evidence to reconcile. A worker may have reached FCM, so retrying
        // could notify twice; quarantine the parent and keep the inbox copy.
        $legacyClaims = StudentNotification::query()
            ->whereDoesntHave('pushDeliveries')
            ->whereNotNull('push_attempted_at')
            ->whereNull('push_sent_at')
            ->whereNull('push_failed_at')
            ->where('push_attempted_at', '<=', now()->subMinutes(15));
        $legacyClaimIds = (clone $legacyClaims)->orderBy('id')->limit(5000)->pluck('id');
        $legacyClaimed = $legacyClaims
            ->whereIn('id', $legacyClaimIds)
            ->update([
                'push_failed_at' => now(),
                'push_failure_code' => 'delivery_unknown_after_worker_loss',
                'updated_at' => now(),
            ]);
        $retiredUntouched = $this->retireUntouchedParents();
        $pending = NotificationPushDelivery::query()->whereIn('status', [
            NotificationPushDelivery::STATUS_PENDING,
            NotificationPushDelivery::STATUS_RETRYABLE,
        ]);
        $unbound = (clone $pending)->whereNotExists(fn ($tokens) => $tokens
            ->selectRaw('1')->from('user_device_tokens as token')
            ->join('student_notifications as parent', 'parent.user_id', '=', 'token.user_id')
            ->whereColumn('parent.id', 'notification_push_deliveries.student_notification_id')
            ->whereColumn('token.id', 'notification_push_deliveries.user_device_token_id'));
        $ineligible = (clone $pending)->whereNotIn(
            'student_notification_id',
            NotificationDeliveryPolicy::eligiblePushNotifications()->select('id')
        );
        [$unboundCount, $unboundNotificationIds] = $this->retireDeviceClaims($unbound, 'token_unbound');
        [$ineligibleCount, $ineligibleNotificationIds] = $this->retireDeviceClaims($ineligible, 'push_preference_changed');

        $expired = (clone $pending)->whereHas('notification', fn ($parent) => $parent
            ->where('created_at', '<', NotificationDeliveryPolicy::pushWindowStart()));
        [$expiredCount, $expiredIds] = $this->retireDeviceClaims($expired, 'delivery_window_expired');

        $staleClaimed = NotificationPushDelivery::query()
            ->where('status', NotificationPushDelivery::STATUS_DISPATCHING)
            ->where('attempted_at', '<=', now()->subMinutes(15))
            ->update([
                // FCM may already have accepted the request. Its API has no
                // application idempotency key, so never duplicate an uncertain
                // device delivery. Keep the authoritative inbox and expose it.
                'status' => NotificationPushDelivery::STATUS_UNKNOWN,
                'failed_at' => now(),
                'failure_code' => 'worker_lost_after_provider_start',
                'updated_at' => now(),
            ]);

        $queued = 0;
        $dispatchFailures = 0;
        NotificationDeliveryPolicy::eligiblePushNotifications()
            ->where('created_at', '>=', NotificationDeliveryPolicy::pushWindowStart())
            ->whereHas('user.deviceTokens')
            ->where(function ($query): void {
                $query->where(function ($untouched): void {
                    $untouched->whereDoesntHave('pushDeliveries')
                        ->whereNull('push_attempted_at')
                        ->whereNull('push_sent_at')
                        ->whereNull('push_failed_at');
                })
                    ->orWhereHas('pushDeliveries', fn ($deliveries) => $deliveries
                        ->whereIn('status', [
                            NotificationPushDelivery::STATUS_PENDING,
                            NotificationPushDelivery::STATUS_RETRYABLE,
                        ]))
                    ->orWhere(function ($rotated): void {
                        // A token row can be replaced after an incomplete
                        // attempt. Queue the inbox item only when no device
                        // accepted it and a current token has no delivery row.
                        $rotated->whereNull('push_sent_at')
                            ->whereHas('pushDeliveries')
                            ->whereDoesntHave('pushDeliveries', fn ($devices) => $devices
                                ->where('status', NotificationPushDelivery::STATUS_ACCEPTED))
                            ->whereRaw(<<<'SQL'
EXISTS (
    SELECT 1
    FROM user_device_tokens current_token
    WHERE current_token.user_id = student_notifications.user_id
      AND NOT EXISTS (
          SELECT 1
          FROM notification_push_deliveries current_delivery
          WHERE current_delivery.student_notification_id = student_notifications.id
            AND current_delivery.user_device_token_id = current_token.id
      )
)
SQL);
                    });
            })
            ->select('id')
            ->orderBy('id')
            ->chunkById(100, function ($notifications) use (&$remaining, &$queued, &$dispatchFailures): bool {
                foreach ($notifications as $notification) {
                    if ($remaining-- <= 0) {
                        return false;
                    }
                    try {
                        DurableJobDispatch::now(
                            new SendUserPushNotification((int) $notification->id)
                        );
                        $queued++;
                    } catch (\Throwable $exception) {
                        $dispatchFailures++;
                        report($exception);
                    }
                }

                return $remaining > 0;
            });

        $this->refreshParentOutcomes($unboundNotificationIds->merge($ineligibleNotificationIds)->merge($expiredIds)->unique());
        $this->reconcileDeviceOutcomes();

        $this->info("Queued {$queued} push job(s); {$dispatchFailures} queue write(s) failed; retired {$retiredUntouched} untouched parent(s), {$unboundCount} unbound and {$ineligibleCount} ineligible and {$expiredCount} expired device claim(s); quarantined {$staleClaimed} uncertain device claim(s) and {$legacyClaimed} legacy claim(s).");

        return self::SUCCESS;
    }

    /**
     * A lost queue write can leave an inbox row without a device ledger. If the
     * account has since become ineligible, the normal work selector cannot pick
     * it up, so settle that parent explicitly instead of reporting it as stale
     * forever. Old untouched pushes expire rather than surprising a learner a
     * week after the inbox event.
     */
    private function retireUntouchedParents(): int
    {
        $retired = 0;
        $settle = function ($query, string $code) use (&$retired): void {
            $ids = (clone $query)->orderBy('id')->limit(5000)->pluck('id');
            if ($ids->isEmpty()) {
                return;
            }
            $retired += $query->whereIn('id', $ids)->update([
                'push_failed_at' => now(),
                'push_failure_code' => $code,
                'updated_at' => now(),
            ]);
        };

        $settle(
            $this->untouchedParents()->whereDoesntHave('user', fn ($users) => $users
                ->where('active', true)->scopes('students')),
            'account_inactive'
        );
        $settle(
            $this->untouchedParents()->whereNot(fn ($query) => NotificationDeliveryPolicy::withPushEligibility($query)),
            'preference_disabled'
        );
        $settle(
            NotificationDeliveryPolicy::withPushEligibility($this->untouchedParents())
                ->whereDoesntHave('user.deviceTokens'),
            'no_registered_device'
        );
        $settle(
            $this->untouchedParents()->where('created_at', '<', NotificationDeliveryPolicy::pushWindowStart()),
            'delivery_window_expired'
        );

        return $retired;
    }

    /** @return array{int, Collection} */
    private function retireDeviceClaims(Builder $eligible, string $code): array
    {
        $parents = (clone $eligible)->orderBy('id')->limit(5000)->pluck('student_notification_id', 'id');
        $count = $eligible->whereKey($parents->keys())->update([
            'status' => NotificationPushDelivery::STATUS_SUPERSEDED,
            'failed_at' => now(),
            'failure_code' => $code,
        ]);

        return [$count, $parents->values()];
    }

    private function untouchedParents(): Builder
    {
        return StudentNotification::query()
            ->whereDoesntHave('pushDeliveries')
            ->whereNull('push_attempted_at')
            ->whereNull('push_sent_at')
            ->whereNull('push_failed_at');
    }

    private function reconcileDeviceOutcomes(): void
    {
        // A worker can exit after updating the device but before refreshing
        // its parent. The outstanding state must survive the next scheduler run.
        $ids = StudentNotification::query()
            ->where(function ($query): void {
                $query->where(function ($unknown): void {
                    $unknown->whereHas('pushDeliveries', fn ($devices) => $devices
                        ->where('status', NotificationPushDelivery::STATUS_UNKNOWN))
                        ->where(fn ($code) => $code->whereNull('push_failure_code')
                            ->orWhere('push_failure_code', '!=', 'delivery_unknown_after_worker_loss'));
                })->orWhere(function ($accepted): void {
                    $accepted->whereNull('push_sent_at')
                        ->whereHas('pushDeliveries', fn ($devices) => $devices
                            ->where('status', NotificationPushDelivery::STATUS_ACCEPTED)->whereNotNull('accepted_at'));
                })->orWhere(function ($terminal): void {
                    $terminal->whereNull('push_failed_at')
                        ->whereHas('pushDeliveries', fn ($devices) => $devices->whereIn('status', [
                            NotificationPushDelivery::STATUS_UNKNOWN,
                            NotificationPushDelivery::STATUS_FAILED,
                            NotificationPushDelivery::STATUS_SUPERSEDED,
                        ]))
                        ->whereDoesntHave('pushDeliveries', fn ($devices) => $devices->whereIn('status', [
                            NotificationPushDelivery::STATUS_PENDING,
                            NotificationPushDelivery::STATUS_DISPATCHING,
                            NotificationPushDelivery::STATUS_RETRYABLE,
                        ]));
                });
            })
            ->orderBy('id')->limit(5000)->pluck('id');

        $this->refreshParentOutcomes($ids);
    }

    private function refreshParentOutcomes(Collection $notificationIds): void
    {
        foreach ($notificationIds as $notificationId) {
            NotificationPushOutcome::refresh((int) $notificationId);
        }
    }
}
