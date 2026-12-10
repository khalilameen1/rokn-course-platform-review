<?php

declare(strict_types=1);

namespace App\Services;

use App\Jobs\RecordQueueHeartbeat;
use App\Models\AccountFileDeletion;
use App\Models\Certificate;
use App\Models\CourseChatTurn;
use App\Models\InternalSignal;
use App\Models\OutboxEvent;
use App\Models\ProjectFeedbackMessage;
use App\Models\StoreNotificationEvent;
use App\Models\StudentNotification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Throwable;

final class OperationalRuntimeService
{
    /** Bounded recovery projection; never exposes or deserializes queued payloads. @return array<string, array<string, mixed>> */
    public function recoveryRecords(): array
    {
        $records = [];
        foreach ($this->failedJobs()['recent'] as $job) {
            $records['job:'.$job['id']] = [
                'kind' => 'job', 'id' => $job['id'], 'title' => $job['queue'],
                'description' => 'مهمة فاشلة #'.$job['id'], 'occurred_at' => $job['failed_at'],
            ];
        }
        foreach ($this->outbox()['failed_events'] ?? [] as $event) {
            $records['event:'.$event->id] = [
                'kind' => 'event', 'id' => (int) $event->id, 'title' => (string) $event->topic,
                'description' => 'حدث #'.$event->id.' · '.$event->attempts.' محاولات', 'occurred_at' => $event->updated_at,
            ];
        }
        if (Schema::hasTable('internal_signals')) {
            $signals = $this->staleInternalSignals()
                ->orderByRaw('CASE WHEN status = ? THEN 0 ELSE 1 END', [InternalSignal::STATUS_FAILED])
                ->oldest('updated_at')->orderBy('id')->limit(10)
                ->get(['id', 'type', 'status', 'attempts', 'updated_at']);
            foreach ($signals as $signal) {
                $state = $signal->status === InternalSignal::STATUS_FAILED ? 'فشلت' : 'متأخرة';
                $records['signal:'.$signal->id] = [
                    'kind' => 'signal', 'id' => (int) $signal->id, 'title' => $signal->type,
                    'description' => 'إشارة #'.$signal->id.' · '.$state.' · '.$signal->attempts.' محاولات',
                    'occurred_at' => $signal->updated_at,
                ];
            }
        }

        return $records;
    }

    /** @return array<string, array{last_heartbeat_at: ?Carbon, heartbeat_age_seconds: int|float|null, healthy: bool}> */
    public function queueHeartbeats(?Carbon $at = null): array
    {
        $at ??= now();
        $maxAge = max(60, (int) config('operations.queue_heartbeat_max_age_seconds', 180));
        $oldestAllowed = $at->copy()->subSeconds($maxAge);
        $defaultQueue = RecordQueueHeartbeat::defaultQueueName();
        $queues = [];
        foreach (RecordQueueHeartbeat::requiredQueues() as $queue) {
            // During a rolling update, the old key can prove only the default queue.
            $heartbeat = $this->cacheDate(
                RecordQueueHeartbeat::cacheKey($queue),
                $queue === $defaultQueue ? RecordQueueHeartbeat::legacyCacheKey() : null,
            );
            $queues[$queue] = [
                'last_heartbeat_at' => $heartbeat,
                'heartbeat_age_seconds' => $heartbeat?->diffInSeconds($at),
                'healthy' => $heartbeat?->gte($oldestAllowed) ?? false,
            ];
        }

        return $queues;
    }

    /**
     * @param  array<string, array{last_heartbeat_at: ?Carbon, heartbeat_age_seconds: int|float|null, healthy: bool}>|null  $queueHeartbeats
     * @return array<string, mixed>
     */
    public function snapshot(?array $queueHeartbeats = null): array
    {
        $now = now();
        $queues = [];
        foreach ($queueHeartbeats ?? $this->queueHeartbeats($now) as $queue => $heartbeat) {
            $queues[$queue] = ['size' => $this->queueSize($queue), ...$heartbeat];
        }

        $scheduler = $this->cacheDate((string) config(
            'operations.scheduler_heartbeat_key',
            'operations:scheduler-heartbeat:v1'
        ));

        return [
            'checked_at' => $now,
            'scheduler' => [
                'last_heartbeat_at' => $scheduler,
                'age_seconds' => $scheduler ? $scheduler->diffInSeconds($now) : null,
                'healthy' => $scheduler?->gte($now->copy()->subSeconds(
                    max(60, (int) config('operations.scheduler_heartbeat_max_age_seconds', 180))
                )) ?? false,
            ],
            'queues' => $queues,
            'failed_jobs' => $this->failedJobs(),
            'outbox' => $this->outbox(),
            'internal_signals' => $this->internalSignals(),
            'notifications' => $this->notifications(),
            'certificates' => $this->certificates(),
            'ai' => $this->ai(),
            'cleanup' => $this->cleanup(),
            'payment_callbacks' => $this->paymentCallbacks(),
            'providers' => $this->providers(),
            'rate_limits' => $this->rateLimits(),
        ];
    }

    /** @return array<string, mixed> */
    private function failedJobs(): array
    {
        if (! Schema::hasTable('failed_jobs')) {
            return ['failed_jobs' => 0, 'recent' => []];
        }

        return [
            'failed_jobs' => (int) DB::table('failed_jobs')->count(),
            'failed_jobs_oldest_at' => DB::table('failed_jobs')->min('failed_at'),
            'by_queue' => DB::table('failed_jobs')
                ->selectRaw('queue, COUNT(*) AS total')
                ->groupBy('queue')
                ->orderByDesc('total')
                ->limit(12)
                ->get()
                ->map(fn ($row): array => ['queue' => (string) $row->queue, 'count' => (int) $row->total])
                ->all(),
            'recent' => DB::table('failed_jobs')
                ->latest('failed_at')
                ->limit(10)
                ->get(['id', 'queue', 'failed_at'])
                ->map(fn ($row): array => [
                    'id' => (int) $row->id,
                    'queue' => (string) $row->queue,
                    'failed_at' => $row->failed_at,
                ])->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function outbox(): array
    {
        if (! Schema::hasTable('outbox_events')) {
            return ['failed' => 0, 'blocked' => 0, 'pending' => 0];
        }
        $base = DB::table('outbox_events');

        return [
            'pending' => (clone $base)->where('status', OutboxEvent::STATUS_PENDING)->count(),
            'processing' => (clone $base)->where('status', OutboxEvent::STATUS_PROCESSING)->count(),
            'failed' => (clone $base)->where('status', OutboxEvent::STATUS_FAILED)->count(),
            'skipped' => (clone $base)->where('status', OutboxEvent::STATUS_SKIPPED)->count(),
            'failed_oldest_at' => (clone $base)->where('status', OutboxEvent::STATUS_FAILED)->min('updated_at'),
            'blocked' => (clone $base)->where('status', OutboxEvent::STATUS_BLOCKED)->count(),
            'blocked_oldest_at' => (clone $base)->where('status', OutboxEvent::STATUS_BLOCKED)->min('updated_at'),
            'failed_events' => (clone $base)
                ->where('status', OutboxEvent::STATUS_FAILED)
                ->latest('updated_at')
                ->limit(10)
                ->get(['id', 'topic', 'aggregate_type', 'aggregate_id', 'attempts', 'updated_at'])
                ->all(),
            'failed_deliveries' => Schema::hasTable('webhook_deliveries')
                ? DB::table('webhook_deliveries')->where('status', 'failed')->count()
                : 0,
        ];
    }

    /** @return array<string, mixed> */
    private function internalSignals(): array
    {
        if (! Schema::hasTable('internal_signals')) {
            return ['stale_internal' => 0, 'pending' => 0, 'processing' => 0];
        }

        $base = InternalSignal::query();
        $stale = $this->staleInternalSignals();

        return [
            'pending' => (clone $base)->where('status', InternalSignal::STATUS_PENDING)->count(),
            'processing' => (clone $base)->where('status', InternalSignal::STATUS_PROCESSING)->count(),
            'stale_internal' => (clone $stale)->count(),
            'stale_internal_oldest_at' => (clone $stale)->min('created_at'),
            'stale_internal_affected' => (clone $stale)
                ->distinct()
                ->count('aggregate_id'),
        ];
    }

    /** @return Builder<InternalSignal> */
    private function staleInternalSignals(): Builder
    {
        $staleBefore = now()->subMinutes(5);

        return InternalSignal::query()
            ->where(function ($query) use ($staleBefore): void {
                $query->where(function ($pending) use ($staleBefore): void {
                    $pending->where('status', InternalSignal::STATUS_PENDING)
                        ->where('created_at', '<=', $staleBefore)
                        ->availableBy($staleBefore);
                })->orWhere('status', InternalSignal::STATUS_FAILED)->orWhere(function ($processing): void {
                    $processing->where('status', InternalSignal::STATUS_PROCESSING)
                        ->where(function ($lease): void {
                            $lease->whereNull('locked_at')->orWhere('locked_at', '<=', InternalSignal::leaseCutoff());
                        });
                });
            });

    }

    /** @return array<string, mixed> */
    private function notifications(): array
    {
        $result = [
            'stale' => 0,
            'stale_affected' => 0,
            'failed_pushes' => 0,
            'failed_pushes_affected' => 0,
            'failed_campaigns' => 0,
            'failed_campaigns_affected' => 0,
        ];
        if (Schema::hasTable('student_notifications')) {
            $hasPushDeadLetter = Schema::hasColumn('student_notifications', 'push_failed_at');
            // One aggregate pass per signal instead of count + distinct count
            // + min over the same rows. The actionable dead-letter filter is
            // served by student_push_actionable_dead_letters (push_sent_at,
            // push_failure_code, push_failed_at, user_id): NOT IN on the second
            // column becomes ranges that skip benign codes, and the index
            // covers the aggregate.
            [$result['stale'], $result['stale_affected'], $result['stale_oldest_at']] = $this->countAffectedOldest(
                StudentNotification::query()->toBase()
                    ->whereNull('push_sent_at')
                    ->when($hasPushDeadLetter, fn ($query) => $query->whereNull('push_failed_at'))
                    ->where('created_at', '<=', now()->subMinutes(15)),
                'created_at'
            );
            if ($hasPushDeadLetter) {
                [
                    $result['failed_pushes'],
                    $result['failed_pushes_affected'],
                    $result['failed_pushes_oldest_at'],
                ] = $this->countAffectedOldest(
                    StudentNotification::query()->failedPushes()
                        // Unclassified historical failures remain visible in campaign history, not actionable alerts.
                        ->whereNotNull('push_failure_code')->toBase(),
                    'push_failed_at'
                );
            }
        }
        if (Schema::hasTable('notification_campaigns')) {
            $failed = DB::table('notification_campaigns')->where('status', 'failed');
            $result['failed_campaigns'] = (clone $failed)->count();
            $result['failed_campaigns_affected'] = (int) (clone $failed)
                ->selectRaw(
                    'COALESCE(SUM(CASE WHEN recipients_count > inbox_count '
                    .'THEN recipients_count - inbox_count ELSE 0 END), 0) AS affected'
                )
                ->value('affected');
            $result['failed_campaigns_oldest_at'] = (clone $failed)->min('failed_at');
        }

        return $result;
    }

    /**
     * COUNT(*), COUNT(DISTINCT user_id) and MIN(column) in one statement.
     *
     * @return array{0:int,1:int,2:mixed}
     */
    private function countAffectedOldest(QueryBuilder $query, string $oldestColumn): array
    {
        $grammar = $query->getGrammar();
        $row = $query->selectRaw(
            'COUNT(*) AS aggregate_count, COUNT(DISTINCT '.$grammar->wrap('user_id').') AS affected_count, '
            .'MIN('.$grammar->wrap($oldestColumn).') AS oldest_value'
        )->first();

        return [
            (int) ($row->aggregate_count ?? 0),
            (int) ($row->affected_count ?? 0),
            $row->oldest_value ?? null,
        ];
    }

    /** @return array<string, mixed> */
    private function certificates(): array
    {
        $empty = [
            'pending_certificates' => 0,
            'pending_certificates_affected' => 0,
            'failed_certificates' => 0,
            'failed_certificates_affected' => 0,
        ];
        if (
            ! Schema::hasTable('certificates')
            || ! Schema::hasColumns('certificates', [
                'recovery_attempts',
                'recovery_failed_at',
            ])
        ) {
            return $empty;
        }

        $staleBefore = Certificate::artifactStaleBefore();
        $pending = Certificate::query()->activeCredential()
            ->where('image_path', 'pending')
            ->whereNull('recovery_failed_at')
            ->where('updated_at', '<=', $staleBefore);
        $failed = Certificate::query()->activeCredential()
            ->whereNotNull('recovery_failed_at');

        return [
            'pending_certificates' => (clone $pending)->count(),
            'pending_certificates_affected' => (clone $pending)->distinct()->count('user_id'),
            'pending_certificates_oldest_at' => (clone $pending)->min('updated_at'),
            'failed_certificates' => (clone $failed)->count(),
            'failed_certificates_affected' => (clone $failed)->distinct()->count('user_id'),
            'failed_certificates_oldest_at' => (clone $failed)->min('recovery_failed_at'),
        ];
    }

    /** @return array<string, mixed> */
    private function ai(): array
    {
        $result = ['stale_messages' => 0, 'stale_messages_affected' => 0, 'expired_reservations' => 0, 'expired_reservations_affected' => 0];
        if (Schema::hasTable('project_feedback_messages')) {
            $stale = ProjectFeedbackMessage::query()
                ->whereIn('status', [
                    ProjectFeedbackMessage::QUEUED,
                    ProjectFeedbackMessage::SENT,
                    ProjectFeedbackMessage::STREAMING,
                ])
                ->where('updated_at', '<=', now()->subMinutes(10));
            $result['stale_messages'] = (clone $stale)->count();
            $result['stale_messages_affected'] = (clone $stale)->distinct()->count('thread_id');
            $result['stale_messages_oldest_at'] = (clone $stale)->min('updated_at');
        }
        if (Schema::hasTable('course_chat_turns')) {
            $stale = CourseChatTurn::query()
                ->where(function ($query): void {
                    $query->where('status', CourseChatTurn::QUEUED)
                        ->where('updated_at', '<=', now()->subSeconds(CourseChatTurn::queuedGraceSeconds()));
                })->orWhere(function ($query): void {
                    $query->where('status', CourseChatTurn::STREAMING)
                        ->where('updated_at', '<=', now()->subSeconds(CourseChatTurn::streamingGraceSeconds()));
                });
            $result['stale_messages'] += (clone $stale)->count();
            $result['stale_messages_affected'] += (clone $stale)->distinct()->count('user_id');
            $oldest = (clone $stale)->min('updated_at');
            if ($oldest && (! isset($result['stale_messages_oldest_at']) || $oldest < $result['stale_messages_oldest_at'])) {
                $result['stale_messages_oldest_at'] = $oldest;
            }
        }
        if (Schema::hasTable('ai_usage_events') && Schema::hasColumn('ai_usage_events', 'reservation_expires_at')) {
            $expired = DB::table('ai_usage_events')
                ->where('status', 'reserved')
                ->where('reservation_expires_at', '<=', now());
            $result['expired_reservations'] = (clone $expired)->count();
            $result['expired_reservations_affected'] = (clone $expired)->distinct()->count('user_id');
            $result['expired_reservations_oldest_at'] = (clone $expired)->min('reservation_expires_at');
        }

        return $result;
    }

    /** @return array<string, mixed> */
    private function cleanup(): array
    {
        $result = [
            'failed_files' => 0,
            'failed_files_affected' => 0,
            'stale_files' => 0,
            'stale_files_affected' => 0,
            'failed_bunny' => 0,
            'failed_bunny_oldest_at' => null,
        ];
        if (Schema::hasTable('account_file_deletions')) {
            $failed = AccountFileDeletion::query()->where('status', AccountFileDeletion::STATUS_FAILED)
                ->where('attempts', '>=', AccountFileDeletion::maximumAttempts());
            $result['failed_files'] = (clone $failed)->count();
            $result['failed_files_affected'] = (clone $failed)->distinct()->count('user_id');
            $result['failed_files_oldest_at'] = (clone $failed)->min('updated_at');
            $stale = AccountFileDeletion::query()
                ->where('status', AccountFileDeletion::STATUS_PROCESSING)
                ->where('updated_at', '<=', now()->subMinutes(AccountFileDeletion::STALE_PROCESSING_MINUTES));
            $result['stale_files'] = (clone $stale)->count();
            $result['stale_files_affected'] = (clone $stale)->distinct()->count('user_id');
            $result['stale_files_oldest_at'] = (clone $stale)->min('updated_at');
        }
        if (Schema::hasTable('bunny_video_cleanup_candidates')) {
            $failed = DB::table('bunny_video_cleanup_candidates')
                ->whereNull('remote_deleted_at')
                ->whereNotNull('last_error')
                ->where('attempts', '>=', 3);
            $result['failed_bunny'] = (clone $failed)->count();
            $result['failed_bunny_oldest_at'] = (clone $failed)->min('last_attempt_at');
        }
        if (Schema::hasTable('bunny_storage_cleanup_candidates')) {
            $failedStorage = DB::table('bunny_storage_cleanup_candidates')
                ->whereNull('completed_at')
                ->whereNotNull('last_error')
                ->where(function ($query): void {
                    if (Schema::hasColumn('bunny_storage_cleanup_candidates', 'quarantined_at')) {
                        $query->whereNotNull('quarantined_at')->orWhere('attempts', '>=', 3);
                    } else {
                        $query->where('attempts', '>=', 3);
                    }
                });
            $result['failed_bunny'] += (clone $failedStorage)->count();
            $oldestStorage = (clone $failedStorage)->min('last_attempt_at');
            if ($oldestStorage && (! $result['failed_bunny_oldest_at'] || $oldestStorage < $result['failed_bunny_oldest_at'])) {
                $result['failed_bunny_oldest_at'] = $oldestStorage;
            }
        }

        return $result;
    }

    /** @return array<string, mixed> */
    private function paymentCallbacks(): array
    {
        $review = 0;
        $oldest = null;
        $stalled = 0;
        $stalledOldest = null;
        if (Schema::hasTable('store_notification_events')) {
            $query = StoreNotificationEvent::query()->needsAttention()->where('status', 'review_required');
            $review += (clone $query)->count();
            $oldest = (clone $query)->min('received_at');

            $stalledQuery = StoreNotificationEvent::query()->needsAttention()->where('status', 'received');
            $stalled = (clone $stalledQuery)->count();
            $stalledOldest = (clone $stalledQuery)->min('received_at');
        }
        if (Schema::hasTable('payment_reconciliation_findings')) {
            $query = DB::table('payment_reconciliation_findings')->where('state', 'open');
            $review += (clone $query)->count();
            $candidate = (clone $query)->min('first_seen_at');
            if ($candidate && (! $oldest || $candidate < $oldest)) {
                $oldest = $candidate;
            }
        }
        $reconciliationStale = 0;
        $reconciliationFailed = 0;
        $reconciliationOldest = null;
        if (Schema::hasTable('payment_reconciliation_checkpoints')) {
            $checkpoint = DB::table('payment_reconciliation_checkpoints')
                ->where('provider', 'kashier')
                ->first(['last_started_at', 'last_completed_at', 'last_error_at']);
            $completedAt = $checkpoint?->last_completed_at;
            $startedAt = $checkpoint?->last_started_at;
            $cutoff = now()->subMinutes(max(
                30,
                (int) config('operations.payment_reconciliation_stale_minutes', 45)
            ));
            if ($startedAt && (! $completedAt || $completedAt < $startedAt) && $startedAt <= $cutoff) {
                $reconciliationStale = 1;
                $reconciliationOldest = $startedAt;
            } elseif ($completedAt && $completedAt <= $cutoff) {
                $reconciliationStale = 1;
                $reconciliationOldest = $completedAt;
            }
            // A failed batch records completion and failure at the same instant.
            if ($checkpoint?->last_error_at) {
                $reconciliationFailed = 1;
                $reconciliationOldest = $checkpoint->last_error_at;
            }
        }

        return [
            'review_required' => $review,
            'review_required_oldest_at' => $oldest,
            'stalled_store_events' => $stalled,
            'stalled_store_events_oldest_at' => $stalledOldest,
            'reconciliation_stale' => $reconciliationStale,
            'reconciliation_stale_oldest_at' => $reconciliationOldest,
            'reconciliation_failed' => $reconciliationFailed,
            'reconciliation_failed_oldest_at' => $reconciliationOldest,
        ];
    }

    private function queueSize(string $queue): ?int
    {
        try {
            return Queue::connection()->size($queue);
        } catch (Throwable) {
            return null;
        }
    }

    /** @return array<string, int|null> */
    private function providers(): array
    {
        return array_map(static function (string $key): ?int {
            try {
                return (int) Cache::has($key);
            } catch (Throwable) {
                return null;
            }
        }, [
            'openrouter_circuit' => OpenRouterService::CIRCUIT_KEY,
            'bunny_circuit' => BunnyService::PROBE_CIRCUIT_KEY,
            'fcm_circuit' => FcmNotificationService::CIRCUIT_KEY,
        ]);
    }

    private function cacheDate(string $key, ?string $fallbackKey = null): ?Carbon
    {
        try {
            $value = Cache::get($key);
            if (($value === null || $value === '') && $fallbackKey !== null) {
                $value = Cache::get($fallbackKey);
            }

            return is_string($value) && $value !== '' ? Carbon::parse($value) : null;
        } catch (Throwable) {
            return null;
        }
    }

    /** @return array<string,mixed> */
    private function rateLimits(): array
    {
        $empty = [
            'last_24h' => 0,
            'affected_actors' => 0,
            'affected_users' => 0,
            'rate_limit_spike' => 0,
            'rate_limit_spike_affected' => 0,
            'top_routes' => [],
        ];
        if (! Schema::hasTable('rate_limit_events')) {
            return $empty;
        }

        $day = DB::table('rate_limit_events')->where('window_started_at', '>=', now()->subDay());
        $recent = DB::table('rate_limit_events')->where('window_started_at', '>=', now()->subMinutes(15));
        $recentHits = (int) (clone $recent)->sum('hit_count');
        $spikeThreshold = max(100, (int) config('rate_limits.operational_spike_15m', 1000));

        return [
            'last_24h' => (int) (clone $day)->sum('hit_count'),
            'affected_actors' => (clone $day)->distinct()->count('bucket_key_hash'),
            'affected_users' => (clone $day)->whereNotNull('user_id')->distinct()->count('user_id'),
            'rate_limit_spike' => $recentHits >= $spikeThreshold ? $recentHits : 0,
            'rate_limit_spike_affected' => (clone $recent)->distinct()->count('bucket_key_hash'),
            'rate_limit_spike_oldest_at' => (clone $recent)->min('window_started_at'),
            'top_routes' => (clone $day)
                ->selectRaw('route_name, SUM(hit_count) AS hits, COUNT(DISTINCT bucket_key_hash) AS actors')
                ->groupBy('route_name')
                ->orderByDesc('hits')
                ->limit(10)
                ->get()
                ->map(fn ($row): array => [
                    'route' => (string) $row->route_name,
                    'hits' => (int) $row->hits,
                    'actors' => (int) $row->actors,
                ])->all(),
        ];
    }
}
