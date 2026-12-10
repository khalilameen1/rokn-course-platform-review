<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\OperationalIncident;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final readonly class OperationalIncidentMonitor
{
    public function __construct(
        private OperationalRuntimeService $runtime,
        private OperationalIncidentMail $incidentMail
    ) {}

    /**
     * @return array{alerts:list<OperationalIncident>,resolved:list<OperationalIncident>}
     */
    public function reconcileIncidents(): array
    {
        if (! Schema::hasTable('operational_incidents')) {
            return ['alerts' => [], 'resolved' => []];
        }
        $snapshot = $this->runtime->snapshot();
        $unknown = collect($snapshot['providers'])->filter(fn ($value) => $value === null)
            ->keys()->map(fn (string $key) => 'provider.'.$key);
        foreach ($snapshot['queues'] as $queue => $state) {
            if ($state['size'] === null) {
                $unknown->push($this->queueCode((string) $queue, 'backlog'));
            }
        }
        $detected = collect($this->detect($snapshot))->keyBy('code');
        $now = now();
        $repeatAfter = $now->copy()->subMinutes(max(
            5,
            (int) config('operations.alert_repeat_minutes', 30)
        ));

        $alerts = DB::transaction(function () use ($detected, $now, $repeatAfter): array {
            $alerts = [];
            foreach ($detected as $code => $item) {
                $incident = OperationalIncident::query()->lockForUpdate()->firstOrNew(['code' => $code]);
                $wasOpen = $incident->exists && $incident->status === OperationalIncident::STATUS_OPEN;
                $escalated = $wasOpen
                    && OperationalIncident::severityRank((string) $item['severity'])
                        > OperationalIncident::severityRank((string) $incident->severity);
                $shouldAlert = ! $wasOpen
                    || $escalated
                    || ! $incident->last_alerted_at
                    || $incident->last_alerted_at->lte($repeatAfter);

                $incident->fill([
                    'category' => $item['category'],
                    'severity' => $item['severity'],
                    'status' => OperationalIncident::STATUS_OPEN,
                    'summary' => $item['summary'],
                    'affected_count' => max(0, (int) $item['affected_count']),
                    'metadata' => $item['metadata'] ?? null,
                    'first_seen_at' => $wasOpen ? $incident->first_seen_at : $now,
                    'last_seen_at' => $now,
                    'resolved_at' => null,
                    'occurrence_count' => $wasOpen
                        ? max(1, (int) $incident->occurrence_count + 1)
                        : 1,
                    'last_alerted_at' => $shouldAlert ? $now : $incident->last_alerted_at,
                ])->save();
                if ($shouldAlert) {
                    $alerts[] = $incident;
                }
            }

            $this->incidentMail->record($alerts, $now);

            return $alerts;
        }, 3);

        $resolved = [];
        OperationalIncident::query()
            ->where('status', OperationalIncident::STATUS_OPEN)
            ->whereNotIn('code', $detected->keys()->merge($unknown)->all())
            ->orderBy('id')
            ->chunkById(100, function ($incidents) use ($now, &$resolved): void {
                foreach ($incidents as $incident) {
                    $incident->forceFill([
                        'status' => OperationalIncident::STATUS_RESOLVED,
                        'resolved_at' => $now,
                        'last_seen_at' => $now,
                    ])->save();
                    $resolved[] = $incident;
                }
            });

        return ['alerts' => $alerts, 'resolved' => $resolved];
    }

    /** @return list<array<string, mixed>> */
    private function detect(array $snapshot): array
    {
        $incidents = [];
        $add = static function (
            string $code,
            string $category,
            string $severity,
            string $summary,
            int $affected,
            array $metadata = []
        ) use (&$incidents): void {
            $incidents[] = compact('code', 'category', 'severity', 'summary') + [
                'affected_count' => max(0, $affected),
                'metadata' => $metadata ?: null,
            ];
        };

        $scheduler = $snapshot['scheduler'];
        if (! $scheduler['healthy']) {
            $age = $scheduler['age_seconds'];
            $add(
                'scheduler.stale',
                'scheduler',
                $this->heartbeatSeverity($age),
                'الجدولة الدورية لا ترسل نبضًا حديثًا',
                1,
                ['age_seconds' => $age]
            );
        }
        foreach ($snapshot['queues'] as $queue => $state) {
            if (! $state['healthy']) {
                $age = $state['heartbeat_age_seconds'];
                $add(
                    $this->queueCode((string) $queue, 'stale'),
                    'queue',
                    $this->heartbeatSeverity($age),
                    'عامل طابور '.$queue.' لا ينفذ مهامًا حديثة',
                    max(1, (int) ($state['size'] ?? 0)),
                    ['queue' => $queue, 'size' => $state['size'], 'age_seconds' => $age]
                );
            }
            $limit = max(1, (int) data_get(
                config('operations.queue_backlog_limits', []),
                (string) $queue,
                1000
            ));
            $size = $state['size'];
            if ($size !== null && $size > $limit) {
                $add(
                    $this->queueCode((string) $queue, 'backlog'),
                    'queue',
                    $size >= $limit * 2 ? OperationalIncident::SEVERITY_CRITICAL : OperationalIncident::SEVERITY_WARNING,
                    'طابور '.$queue.' ينمو أسرع من الاستهلاك',
                    (int) $size,
                    ['queue' => $queue, 'size' => $size, 'limit' => $limit]
                );
            }
        }

        foreach ([
            ['failed_jobs', 'queue', 'تعطلت مهام ووصلت إلى قائمة الفشل'],
            ['failed', 'webhook', 'أحداث webhook وصلت إلى قائمة الفشل'],
            ['blocked', 'webhook', 'أحداث webhook تنتظر حدثًا أقدم لم يكتمل'],
            ['stale_internal', 'internal_signal', 'آثار داخلية مهمة تنتظر الاستعادة'],
            ['stale', 'notification', 'إشعارات لم تصل إلى push بعد المهلة'],
            ['failed_pushes', 'notification', 'إشعارات push استنفدت محاولاتها'],
            ['failed_campaigns', 'notification', 'حملات إشعار تعطلت قبل اكتمال البريد الداخلي'],
            ['pending_certificates', 'certificate', 'شهادات مستحقة ما زال ملفها معلقًا'],
            ['failed_certificates', 'certificate', 'استعادة ملفات شهادات تعطلت'],
            ['stale_messages', 'ai', 'ردود AI بقيت معلقة بعد مهلة العامل'],
            ['expired_reservations', 'ai', 'حجوزات تكلفة AI انتهت دون تسوية'],
            ['failed_files', 'cleanup', 'ملفات حسابات محذوفة لم تُحذف بعد المحاولات'],
            ['stale_files', 'cleanup', 'مهام حذف ملفات توقفت أثناء التنفيذ'],
            ['failed_bunny', 'cleanup', 'تنظيف فيديوهات Bunny يتكرر فشله'],
            ['review_required', 'payment', 'إشعارات دفع تحتاج مطابقة تشغيلية'],
            ['stalled_store_events', 'payment', 'إشعارات متجر استُلمت ولم يكتمل تصنيفها'],
            ['reconciliation_stale', 'payment', 'مطابقة Kashier الدورية لم تكتمل في موعدها'],
            ['reconciliation_failed', 'payment', 'آخر دورة مطابقة مع Kashier تعطلت'],
            ['openrouter_circuit', 'provider', 'دائرة حماية OpenRouter مفتوحة بعد أعطال متتابعة'],
            ['bunny_circuit', 'provider', 'دائرة حماية فحص Bunny مفتوحة بعد أعطال متتابعة'],
            ['fcm_circuit', 'provider', 'دائرة حماية FCM مفتوحة بعد أعطال متتابعة'],
            ['rate_limit_spike', 'abuse', 'قفزة كبيرة في الطلبات المرفوضة تحتاج مراجعة المصدر والمسار'],
        ] as [$key, $category, $summary]) {
            $source = match ($key) {
                'failed_jobs' => $snapshot['failed_jobs'],
                'failed', 'blocked' => $snapshot['outbox'],
                'stale_internal' => $snapshot['internal_signals'],
                'stale', 'failed_pushes', 'failed_campaigns' => $snapshot['notifications'],
                'pending_certificates', 'failed_certificates' => $snapshot['certificates'],
                'stale_messages', 'expired_reservations' => $snapshot['ai'],
                'failed_files', 'stale_files', 'failed_bunny' => $snapshot['cleanup'],
                'openrouter_circuit', 'bunny_circuit', 'fcm_circuit' => $snapshot['providers'],
                'rate_limit_spike' => $snapshot['rate_limits'],
                default => $snapshot['payment_callbacks'],
            };
            $count = (int) ($source[$key] ?? 0);
            if ($count <= 0) {
                continue;
            }
            $affected = (int) ($source[$key.'_affected'] ?? $count);
            $add(
                $category.'.'.$key,
                $category,
                $count >= 20 || in_array($key, ['failed', 'expired_reservations'], true)
                    ? OperationalIncident::SEVERITY_CRITICAL
                    : OperationalIncident::SEVERITY_WARNING,
                $summary,
                $affected,
                ['count' => $count, 'oldest_at' => $source[$key.'_oldest_at'] ?? null]
            );
        }

        return $incidents;
    }

    private function queueCode(string $queue, string $condition): string
    {
        return 'queue.'.preg_replace('/[^a-z0-9_-]/i', '_', $queue).'.'.$condition;
    }

    private function heartbeatSeverity(int|float|null $age): string
    {
        return $age === null || $age >= 600
            ? OperationalIncident::SEVERITY_CRITICAL
            : OperationalIncident::SEVERITY_WARNING;
    }
}
