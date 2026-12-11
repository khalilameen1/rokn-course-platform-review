<?php

declare(strict_types=1);

namespace App\Services;

use App\Jobs\SendStudentNotification;
use App\Models\NotificationCampaign;
use App\Models\NotificationCampaignRecipient;
use App\Models\StudentNotification;
use App\Support\DurableJobDispatch;
use App\Support\NotificationCampaignIntent;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class NotificationCampaignService
{
    public function __construct(private readonly StudentNotificationPresentationService $presentation) {}

    public function queue(NotificationCampaignIntent $intent): bool
    {
        $deliveryKey = $intent->deliveryKey;
        $presentation = $this->presentation->for(
            new StudentNotification([
                'notification_type' => $intent->notificationType,
                'notifiable_type' => $intent->notifiableType,
                'notifiable_id' => $intent->notifiableId,
                'link' => $intent->link,
                'image_url' => $intent->imageUrl,
                'action_label_ar' => $intent->actionLabelAr,
                'action_label_en' => $intent->actionLabelEn,
            ])
        );
        $link = $presentation['link'];
        $imageUrl = $presentation['image_url'];
        $actionLabelAr = $presentation['action_label_ar'];
        $actionLabelEn = $presentation['action_label_en'];

        $requestedAt = $intent->scheduledAt
            ? Carbon::instance($intent->scheduledAt)->utc()
            : now();
        $allowedAt = NotificationDeliveryPolicy::nextAllowedAt($intent->notificationType, $requestedAt);
        $isScheduled = $intent->scheduledAt !== null || $allowedAt->isAfter(now()->addSeconds(30));
        $scheduledAt = $isScheduled ? $allowedAt : null;
        $campaignValues = [
            'notification_type' => $intent->notificationType,
            'audience' => $intent->audience->selector,
            'course_id' => $intent->audience->courseId,
            'notifiable_type' => $intent->notifiableType,
            'notifiable_id' => $intent->notifiableId,
            'user_ids' => array_values($intent->audience->userIds),
            'exclude_user_ids' => array_values($intent->audience->excludeUserIds),
            'authored_by' => $intent->authoredBy,
            'title_ar' => $intent->titleAr,
            'title_en' => $intent->titleEn,
            'message_ar' => $intent->messageAr,
            'message_en' => $intent->messageEn,
            'action_label_ar' => $actionLabelAr,
            'action_label_en' => $actionLabelEn,
            'link' => $link,
            'image_url' => $imageUrl,
            'status' => $isScheduled
                ? NotificationCampaign::STATUS_SCHEDULED
                : NotificationCampaign::STATUS_QUEUED,
            'queued_at' => $isScheduled ? null : now(),
        ];
        $campaignValues['scheduled_at'] = $isScheduled ? $scheduledAt : null;
        $campaign = NotificationCampaign::query()->firstOrCreate(
            ['delivery_key' => $deliveryKey],
            $campaignValues
        );

        if (! $campaign->wasRecentlyCreated) {
            if (! $this->sameImmutablePayload($campaign, $campaignValues, $intent)) {
                throw new \DomainException('notification_delivery_key_payload_mismatch');
            }

            return false;
        }

        if ($isScheduled) {
            return true;
        }

        // A queue connection can fail when the commit callback actually runs,
        // after the campaign and its image reference are already durable. Do
        // not turn that committed campaign into a false failed form submit (or
        // let the controller delete its image). Persist a retryable dead letter
        // while keeping the dashboard request successful and truthful.
        DB::afterCommit(static function () use ($deliveryKey, $campaign): void {
            try {
                DurableJobDispatch::now(new SendStudentNotification($deliveryKey));
            } catch (\Throwable $exception) {
                NotificationCampaign::query()
                    ->whereKey($campaign->getKey())
                    ->where('status', NotificationCampaign::STATUS_QUEUED)
                    ->update([
                        'status' => NotificationCampaign::STATUS_FAILED,
                        'failed_at' => now(),
                        'failure_code' => 'queue_'.substr(hash('sha256', $exception::class), 0, 12),
                        'updated_at' => now(),
                    ]);
                \App\Events\DashboardListChanged::notify('notifications');
                report($exception);
            }
        });

        return true;
    }

    /**
     * Manually recover a campaign after automatic delivery recovery is exhausted.
     * Existing inbox rows keep the same delivery key, so the retry fills only the
     * missing recipients instead of creating a second notification.
     */
    public function retry(NotificationCampaign $campaign): bool
    {
        $claimed = NotificationCampaign::query()
            ->whereKey($campaign->getKey())
            ->where('status', NotificationCampaign::STATUS_FAILED)
            ->update([
                'status' => NotificationCampaign::STATUS_QUEUED,
                'retry_count' => 0,
                'queued_at' => now(),
                'coordinator_finished_at' => null,
                'completed_at' => null,
                'failed_at' => null,
                'failure_code' => null,
                'updated_at' => now(),
            ]);

        if ($claimed !== 1) {
            return false;
        }

        $job = $this->jobForCampaign($campaign);

        try {
            DurableJobDispatch::afterCommit($job);
        } catch (\Throwable $exception) {
            NotificationCampaign::query()
                ->whereKey($campaign->getKey())
                ->where('status', NotificationCampaign::STATUS_QUEUED)
                ->update([
                    'status' => NotificationCampaign::STATUS_FAILED,
                    'failed_at' => now(),
                    'failure_code' => 'queue_'.substr(hash('sha256', $exception::class), 0, 12),
                    'updated_at' => now(),
                ]);
            \App\Events\DashboardListChanged::notify('notifications');
            throw $exception;
        }

        \App\Events\DashboardListChanged::notify('notifications');

        return true;
    }

    /**
     * Withdraw a campaign that has not started selecting recipients.
     *
     * One conditional UPDATE is the whole transition. The scheduler releases
     * a campaign with `status = scheduled -> queued` and the coordinator job
     * claims it with `status IN (queued, delivering) -> delivering`; both are
     * compare-and-set on the same row. Whichever write lands first wins, so a
     * cancelled campaign is never claimed and a claimed one is never
     * cancelled. Queued campaigns are only cancellable while no recipient has
     * been selected (a manual retry re-queues a campaign that already
     * delivered to part of its audience, which must not be half-cancelled).
     */
    public function cancel(NotificationCampaign $campaign): bool
    {
        $cancelled = NotificationCampaign::query()
            ->whereKey($campaign->getKey())
            ->where(function ($cancellable): void {
                $cancellable->where('status', NotificationCampaign::STATUS_SCHEDULED)
                    ->orWhere(function ($queued): void {
                        $queued->where('status', NotificationCampaign::STATUS_QUEUED)
                            ->where(fn ($cursor) => $cursor->whereNull('selection_cursor')->orWhere('selection_cursor', 0))
                            ->whereNull('selection_finished_at')
                            ->whereNotExists(function ($recipients): void {
                                $recipients->selectRaw('1')
                                    ->from('notification_campaign_recipients')
                                    ->whereColumn('notification_campaign_recipients.notification_campaign_id', 'notification_campaigns.id');
                            });
                    });
            })
            ->update([
                'status' => NotificationCampaign::STATUS_CANCELLED,
                'coordinator_finished_at' => now(),
                'completed_at' => null,
                'failed_at' => null,
                'failure_code' => 'cancelled_by_staff',
                'updated_at' => now(),
            ]) === 1;
        if ($cancelled) {
            \App\Events\DashboardListChanged::notify('notifications');
        }

        return $cancelled;
    }

    /** Whether the dashboard should offer cancel; cancel() remains the authority. */
    public static function looksCancellable(NotificationCampaign $campaign): bool
    {
        return $campaign->status === NotificationCampaign::STATUS_SCHEDULED
            || ($campaign->status === NotificationCampaign::STATUS_QUEUED
                && (int) $campaign->selection_cursor === 0
                && $campaign->selection_finished_at === null);
    }

    public function jobForCampaign(NotificationCampaign $campaign): SendStudentNotification
    {
        return new SendStudentNotification((string) $campaign->delivery_key);
    }

    public function refreshProgress(int $campaignId): void
    {
        DB::transaction(function () use ($campaignId): void {
            $campaign = NotificationCampaign::query()->whereKey($campaignId)
                ->where('status', NotificationCampaign::STATUS_DELIVERING)->lockForUpdate()->first();
            if ($campaign) {
                $this->recordProgress($campaign);
            }
        }, 3);
    }

    public function finishWithdrawnCourse(int $campaignId): void
    {
        DB::transaction(function () use ($campaignId): void {
            $campaign = NotificationCampaign::query()->whereKey($campaignId)->whereIn('status', [
                NotificationCampaign::STATUS_QUEUED,
                NotificationCampaign::STATUS_SCHEDULED,
                NotificationCampaign::STATUS_DELIVERING,
            ])->lockForUpdate()->first();
            if (! $campaign) {
                return;
            }

            $now = now();
            $campaign->recipients()->whereIn('status', [
                NotificationCampaignRecipient::STATUS_PENDING,
                NotificationCampaignRecipient::STATUS_DELIVERING,
            ])->update([
                'status' => NotificationCampaignRecipient::STATUS_SKIPPED,
                'resolved_at' => $now,
                'resolution_code' => NotificationCampaign::COURSE_WITHDRAWN,
                'updated_at' => $now,
            ]);
            $campaign->forceFill([
                'selection_finished_at' => $campaign->selection_finished_at ?? $now,
                'coordinator_finished_at' => $now,
                'failure_code' => NotificationCampaign::COURSE_WITHDRAWN,
            ]);
            $this->recordProgress($campaign, withdrawn: true);
        }, 3);
    }

    /** Recount while holding the campaign lock so concurrent chunks cannot overwrite newer progress. */
    private function recordProgress(NotificationCampaign $campaign, bool $withdrawn = false): void
    {
        $counts = $campaign->recipients()->getQuery()->toBase()
            ->selectRaw('COUNT(*) AS selected_count')
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) AS inbox_count', [NotificationCampaignRecipient::STATUS_INBOX])
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) AS skipped_count', [NotificationCampaignRecipient::STATUS_SKIPPED])
            ->firstOrFail();
        $inbox = (int) $counts->inbox_count;
        $skipped = (int) $counts->skipped_count;
        $resolved = $inbox + $skipped;
        $selected = $withdrawn ? (int) $counts->selected_count : $campaign->recipients_count;
        $complete = $campaign->selection_finished_at !== null && $resolved >= $selected;

        $campaign->forceFill([
            'recipients_count' => $selected,
            'inbox_count' => $inbox,
            'skipped_count' => $skipped,
            'resolved_count' => $resolved,
            'status' => $complete ? NotificationCampaign::STATUS_COMPLETED : NotificationCampaign::STATUS_DELIVERING,
            'completed_at' => $complete ? now() : null,
            'failed_at' => null,
            'failure_code' => $complete && ! $withdrawn ? null : $campaign->failure_code,
        ])->save();
    }

    /** @param array<string,mixed> $expected */
    private function sameImmutablePayload(
        NotificationCampaign $campaign,
        array $expected,
        NotificationCampaignIntent $intent
    ): bool {
        foreach ([
            'notification_type', 'audience', 'notifiable_type', 'title_ar', 'title_en',
            'message_ar', 'message_en',
        ] as $field) {
            if ((string) ($campaign->{$field} ?? '') !== (string) ($expected[$field] ?? '')) {
                return false;
            }
        }
        foreach (['course_id', 'notifiable_id'] as $field) {
            if ((int) ($campaign->{$field} ?? 0) !== (int) ($expected[$field] ?? 0)) {
                return false;
            }
        }
        if ((int) ($campaign->authored_by ?? 0) !== (int) ($expected['authored_by'] ?? 0)) {
            return false;
        }
        if ($intent->hasExplicitImage()
            && (string) ($campaign->image_url ?? '') !== (string) ($expected['image_url'] ?? '')) {
            return false;
        }

        // The destination and CTA are presentation snapshots. A course can be
        // withdrawn between attempts, so recomputing them must not make a retry
        // of the same delivery key look like a different campaign. The first
        // committed snapshot remains authoritative.

        return $intent->audience->matchesRecipients(
            (array) ($campaign->user_ids ?? []),
            (array) ($campaign->exclude_user_ids ?? [])
        );
    }
}
