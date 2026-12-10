<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\FeedbackAttachment;
use App\Jobs\DeliverReportMessage;
use App\Models\FeedbackReport;
use App\Models\SupportCaseEvent;
use App\Models\SupportCaseMessage;
use App\Models\User;
use App\Support\StudentNotificationIntent;
use Carbon\CarbonInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class SupportCaseService
{
    public const CLOSED_STATUSES = ['resolved', 'closed', 'dismissed'];

    public function __construct(
        private readonly StudentNotificationService $notifications,
        private readonly SupportCaseScreenshotService $screenshots,
        private readonly StoredFileDeletionService $files
    ) {}

    public function pruneExpired(int $limit): int
    {
        if (! Schema::hasTable('feedback_reports') || ! Schema::hasColumn('feedback_reports', 'retention_until')) {
            return 0;
        }
        $hasAttachments = Schema::hasTable('feedback_attachments');
        $reports = app(ChatwootReports::class);
        $expired = FeedbackReport::query()->whereIn('status', self::CLOSED_STATUSES)
            ->where('retention_until', '<=', now());
        $ids = (clone $expired)->orderBy('id')->limit($limit)->pluck('id');
        $deleted = 0;
        foreach ($ids as $id) {
            $deleted += (int) $reports->withReportLock((int) $id, fn () => DB::transaction(function () use ($expired, $id, $hasAttachments, $reports): int {
                $report = (clone $expired)->lockForUpdate()->find($id);
                if (! $report) {
                    return 0;
                }
                // Persist remote erasure before cascading the only local thread reference.
                $reports->recordThreadDeletion((int) $id);
                if ($hasAttachments) {
                    $releasedFiles = FeedbackAttachment::query()->where('feedback_report_id', $id)
                        ->orderBy('id')->lockForUpdate()->get(['disk', 'path'])
                        ->map(fn (FeedbackAttachment $file): array => ['disk' => (string) $file->disk, 'path' => (string) $file->path])
                        ->all();
                    $this->files->queueReleasedFiles($releasedFiles);
                }

                return (int) $report->delete();
            }, 3));
        }

        return $deleted;
    }

    public function recordChatwootReply(int $inboxId, int $conversationId, int $messageId): void
    {
        $reportId = DB::table('report_conversations')->where('account_key', app(ChatwootReports::class)->accountKey())
            ->where('inbox_id', $inboxId)->where('conversation_id', $conversationId)->value('report_id');
        if (! $reportId) {
            return;
        }
        DB::transaction(function () use ($reportId, $messageId): void {
            $report = FeedbackReport::query()->lockForUpdate()->find($reportId);
            if (! $report?->user || ! DB::table('report_reply_receipts')->insertOrIgnore([
                'report_id' => $reportId, 'message_id' => $messageId,
            ])) {
                return;
            }
            $report->update(['last_staff_message_at' => now(), 'version' => $report->version + 1,
                'status' => $report->status === 'new' ? 'reviewing' : $report->status]);
            $this->event($report, null, 'staff_replied');
            $this->notifyReply($report, 'chatwoot:'.$messageId);
        }, 3);
    }

    public function appendLearnerMessage(
        FeedbackReport $report,
        User $user,
        string $body,
        string $clientRequestId,
        ?UploadedFile $screenshot = null
    ): SupportCaseMessage {
        abort_unless((int) $report->user_id === (int) $user->id, 404);
        $body = trim($body);
        $fingerprint = hash('sha256', json_encode([
            'body' => $body,
            'attachment' => $this->screenshots->fingerprint($screenshot),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        $existing = SupportCaseMessage::query()
            ->where('feedback_report_id', $report->id)
            ->where('client_request_id', $clientRequestId)
            ->first();
        if ($existing) {
            abort_unless(hash_equals((string) $existing->request_fingerprint, $fingerprint), 409);

            return $existing;
        }

        $stagedAttachment = $screenshot
            ? $this->screenshots->stage($report, $clientRequestId, $screenshot)
            : null;

        return DB::transaction(function () use (
            $report,
            $user,
            $body,
            $clientRequestId,
            $fingerprint,
            $stagedAttachment
        ): SupportCaseMessage {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $locked = FeedbackReport::query()->where('user_id', $user->id)->lockForUpdate()->findOrFail($report->id);
            $existing = SupportCaseMessage::query()
                ->where('feedback_report_id', $locked->id)
                ->where('client_request_id', $clientRequestId)
                ->first();
            if ($existing) {
                abort_unless(hash_equals((string) $existing->request_fingerprint, $fingerprint), 409);

                return $existing;
            }

            $fromStatus = (string) $locked->status;
            $reopened = in_array($fromStatus, self::CLOSED_STATUSES, true);
            $message = SupportCaseMessage::query()->create([
                'public_id' => (string) Str::ulid(),
                'feedback_report_id' => $locked->id,
                'author_id' => $user->id,
                'author_type' => SupportCaseMessage::AUTHOR_LEARNER,
                'visibility' => SupportCaseMessage::VISIBILITY_CUSTOMER,
                'body' => $body,
                'client_request_id' => $clientRequestId,
                'request_fingerprint' => $fingerprint,
            ]);

            if ($stagedAttachment) {
                $this->screenshots->attach($locked, $message, $stagedAttachment);
            }

            $updates = [
                'last_user_message_at' => now(),
                'version' => (int) $locked->version + 1,
                'updated_at' => now(),
            ];
            if ($fromStatus === 'waiting_for_user' || $reopened) {
                $updates['status'] = 'reviewing';
            }
            if ($reopened) {
                $updates += [
                    'resolved_at' => null,
                    'closed_at' => null,
                    'reopened_at' => now(),
                ];
            }
            $locked->update($updates);
            DeliverReportMessage::dispatch($message->id);
            $this->event($locked, $user->id, $reopened ? 'reopened' : 'learner_replied', $fromStatus, $updates['status'] ?? $fromStatus);

            return $message;
        }, 3);
    }

    public function appendStaffMessage(
        FeedbackReport $report,
        User $staff,
        string $body,
        string $visibility,
        string $clientRequestId,
        int $expectedVersion
    ): SupportCaseMessage {
        abort_if($report->user_id, 409, 'افتح محادثة البلاغ للرد');
        $body = trim($body);
        $visibility = $visibility === SupportCaseMessage::VISIBILITY_INTERNAL
            ? SupportCaseMessage::VISIBILITY_INTERNAL
            : SupportCaseMessage::VISIBILITY_CUSTOMER;
        $fingerprint = hash('sha256', $visibility.'|'.$body);

        $message = DB::transaction(function () use (
            $report,
            $staff,
            $body,
            $visibility,
            $clientRequestId,
            $expectedVersion,
            $fingerprint
        ): SupportCaseMessage {
            if ($report->user_id) {
                User::withTrashed()->whereKey($report->user_id)->lockForUpdate()->first();
            }
            $locked = FeedbackReport::query()->lockForUpdate()->findOrFail($report->id);
            $existing = SupportCaseMessage::query()
                ->where('feedback_report_id', $locked->id)
                ->where('client_request_id', $clientRequestId)
                ->first();
            if ($existing) {
                abort_unless(hash_equals((string) $existing->request_fingerprint, $fingerprint), 409);

                return $existing;
            }
            abort_if((int) $locked->version !== $expectedVersion, 409, "عدّل شخص آخر هذه الحالة\nحدّث الصفحة ثم أعد المحاولة");

            $message = SupportCaseMessage::query()->create([
                'public_id' => (string) Str::ulid(),
                'feedback_report_id' => $locked->id,
                'author_id' => $staff->id,
                'author_type' => SupportCaseMessage::AUTHOR_STAFF,
                'visibility' => $visibility,
                'body' => $body,
                'client_request_id' => $clientRequestId,
                'request_fingerprint' => $fingerprint,
            ]);
            $updates = ['version' => (int) $locked->version + 1, 'updated_at' => now()];
            if ($visibility === SupportCaseMessage::VISIBILITY_CUSTOMER) {
                $updates['last_staff_message_at'] = now();
                if ($locked->status === 'new') {
                    $updates['status'] = 'reviewing';
                }
            }
            $locked->update($updates);
            $this->event($locked, $staff->id, $visibility === 'internal' ? 'internal_note' : 'staff_replied');

            return $message;
        }, 3);

        return $message;
    }

    /** @param array<string, mixed> $validated Validated staff state edit, including expected version. */
    public function updateState(FeedbackReport $feedback, array $validated, ?int $actorId): void
    {
        DB::transaction(function () use ($feedback, $validated, $actorId): void {
            if ($feedback->user_id) {
                User::withTrashed()->whereKey($feedback->user_id)->lockForUpdate()->first();
            }
            $locked = FeedbackReport::query()->lockForUpdate()->findOrFail($feedback->id);
            $fromStatus = (string) $locked->status;
            $closed = in_array($validated['status'], self::CLOSED_STATUSES, true);
            $desiredAssignedTo = isset($validated['assigned_to'])
                ? (int) $validated['assigned_to']
                : null;
            $desiredResolutionKind = $closed
                ? ($validated['resolution_kind'] ?? null)
                : null;
            if ((int) $locked->version !== (int) $validated['version']) {
                // A browser may retry the same form after the first response was
                // lost. Treat an already-applied desired state as success, while
                // retaining optimistic locking for every genuinely stale edit.
                $alreadyApplied = $fromStatus === $validated['status']
                    && (string) $locked->priority === $validated['priority']
                    && ($locked->assigned_to === null ? null : (int) $locked->assigned_to) === $desiredAssignedTo
                    && ($locked->resolution_kind ?: null) === $desiredResolutionKind;
                abort_unless($alreadyApplied, 409, "عدّل شخص آخر هذه الحالة\nحدّث الصفحة ثم أعد المحاولة");

                return;
            }
            $statusChanged = $fromStatus !== $validated['status'];
            $updates = [
                'status' => $validated['status'],
                'priority' => $validated['priority'],
                'assigned_to' => $desiredAssignedTo,
                'resolution_kind' => $desiredResolutionKind,
                'resolved_at' => $validated['status'] === 'resolved' ? ($locked->resolved_at ?: now()) : null,
                'closed_at' => in_array($validated['status'], ['closed', 'dismissed'], true)
                    ? ($locked->closed_at ?: now()) : null,
                'version' => (int) $locked->version + 1,
            ];
            if (! $locked->last_staff_message_at && $locked->priority !== $validated['priority']) {
                $updates['first_response_due_at'] = $this->firstResponseDueAt($validated['priority']);
            }
            $locked->update($updates);
            $this->event($locked, $actorId, 'updated', $fromStatus, $validated['status'], [
                'assigned_to' => $updates['assigned_to'],
                'priority' => $updates['priority'],
                'resolution_kind' => $updates['resolution_kind'],
            ]);
            if ($statusChanged && in_array($validated['status'], ['waiting_for_user', 'resolved', 'closed'], true)) {
                $this->notifyStatus(
                    $locked,
                    $validated['status'],
                    'support-case:'.$locked->id.':status:'.$validated['status'].':v'.$updates['version']
                );
            }
        }, 3);
    }

    public function firstResponseDueAt(string $priority = 'normal'): CarbonInterface
    {
        $hours = ['urgent' => 2, 'high' => 8, 'normal' => 24, 'low' => 72][$priority] ?? 24;

        return now()->addHours($hours);
    }

    public function notifyStatus(FeedbackReport $report, string $status, string $deliveryKey): void
    {
        $user = $report->user;
        if (! $user) {
            return;
        }
        [$titleAr, $messageAr] = match ($status) {
            'resolved' => ['تم حل البلاغ', 'راجع رد فريق الدعم على البلاغ '.FeedbackReport::caseNumber((string) $report->public_id)],
            'waiting_for_user' => ['ينتظر الدعم ردك', 'أرسل التفاصيل المطلوبة في البلاغ '.FeedbackReport::caseNumber((string) $report->public_id)],
            default => ['تحديث على بلاغك', 'راجع آخر تحديث على البلاغ '.FeedbackReport::caseNumber((string) $report->public_id)],
        };
        $this->notifications->notifyUser(
            $user,
            new StudentNotificationIntent(
                notificationType: StudentNotificationService::TYPE_SUPPORT_CASE_UPDATE,
                titleAr: $titleAr,
                titleEn: 'Support case updated',
                messageAr: $messageAr,
                messageEn: 'Your support case was updated',
                link: 'rokn://support/'.$report->public_id,
                notifiableType: FeedbackReport::class,
                notifiableId: (int) $report->id,
                deliveryKey: $deliveryKey,
                templateVariables: ['case' => FeedbackReport::caseNumber((string) $report->public_id)]
            )
        );
    }

    public function event(
        FeedbackReport $report,
        ?int $actorId,
        string $type,
        ?string $fromStatus = null,
        ?string $toStatus = null,
        array $metadata = []
    ): SupportCaseEvent {
        return SupportCaseEvent::query()->create([
            'feedback_report_id' => $report->id,
            'actor_id' => $actorId,
            'event_type' => $type,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'metadata' => $this->safeEventMetadata($metadata),
        ]);
    }

    public function notifyReply(FeedbackReport $report, string $receipt): void
    {
        $user = $report->user;
        if (! $user) {
            return;
        }
        $this->notifications->notifyUser(
            $user,
            new StudentNotificationIntent(
                notificationType: StudentNotificationService::TYPE_SUPPORT_CASE_UPDATE,
                titleAr: 'رد فريق الدعم',
                titleEn: 'Support replied',
                messageAr: 'لديك رد جديد على البلاغ '.FeedbackReport::caseNumber((string) $report->public_id),
                messageEn: 'You have a new support reply',
                link: 'rokn://support/'.$report->public_id,
                notifiableType: FeedbackReport::class,
                notifiableId: (int) $report->id,
                deliveryKey: 'support-case:'.$report->id.':'.$receipt,
                templateVariables: ['case' => FeedbackReport::caseNumber((string) $report->public_id)]
            )
        );
    }

    private function safeEventMetadata(array $metadata): array
    {
        return array_intersect_key($metadata, array_flip([
            'assigned_to', 'priority', 'resolution_kind', 'order_id', 'compensation_event_key',
        ]));
    }
}
