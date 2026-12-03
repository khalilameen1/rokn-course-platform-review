<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Certificate;
use App\Models\ProductEvent;
use App\Models\ProjectSubmission;
use App\Support\BusinessClock;
use App\Support\ReportPeriod;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class ProductAnalyticsService
{
    public function __construct(private readonly PurchaseFunnelReportService $purchaseFunnel,
        private readonly LessonCompletionReportService $lessonCompletion) {}

    /** @return array<string, mixed> */
    public function overview(?int $courseId = null, ?ReportPeriod $period = null): array
    {
        $period ??= ReportPeriod::fromKey('30d');
        $quality = $this->quality($courseId, $period);
        $previousPeriod = $period->previous();
        $previousQuality = $previousPeriod ? $this->quality($courseId, $previousPeriod) : null;
        $ai = app(AiUsageReportService::class)->summary($period, $courseId);
        $previousAi = $previousPeriod
            ? app(AiUsageReportService::class)->summary($previousPeriod, $courseId)
            : null;
        $previousActivity = $previousPeriod
            ? collect($this->activity($courseId, $previousPeriod))->keyBy('event')
            : collect();
        $activity = collect($this->activity($courseId, $period))->map(
            fn (array $step): array => $step + [
                'change' => ReportPeriod::compare($step['total'], $previousActivity->get($step['event'])['total'] ?? null),
            ]
        )->all();

        $attribution = $this->activityScope($courseId, $period)
            ->whereIn('event_name', ['course_opened', 'purchase_started', 'purchase_completed'])
            ->selectRaw("source, COALESCE(campaign_key, '') as campaign, event_name, COUNT(*) as total, COUNT(DISTINCT actor_key) as actors")
            ->groupBy('source', 'campaign_key', 'event_name')
            ->orderByDesc('total')
            ->limit(100)
            ->get()
            ->map(fn ($row): array => [
                'source' => (string) $row->source,
                'campaign' => (string) $row->campaign,
                'event' => (string) $row->event_name,
                'total' => (int) $row->total,
                'actors' => (int) $row->actors,
            ]);

        return [
            'period' => $period,
            'course_id' => $courseId,
            'activity' => $activity,
            'purchase_funnel' => $this->purchaseFunnel->report($courseId, $period),
            'lesson_completion' => $this->lessonCompletion->report($courseId, $period),
            'cohorts' => $this->acquisitionCohorts($period, $courseId),
            'attribution' => $attribution,
            'quality' => $quality,
            'ai' => $ai,
            'changes' => [
                'actors' => ReportPeriod::compare($quality['actors'], $previousQuality['actors'] ?? null),
                'sessions' => ReportPeriod::compare($quality['sessions'], $previousQuality['sessions'] ?? null),
                'events' => ReportPeriod::compare($quality['events'], $previousQuality['events'] ?? null),
                'cost_usd' => ReportPeriod::compare(
                    $ai['cost_complete'] ? $ai['cost_usd'] : null,
                    ($previousAi['cost_complete'] ?? false) ? $previousAi['cost_usd'] : null
                ),
            ],
        ];
    }

    /** Independent counts are activity, never sequential conversion. */
    private function activity(?int $courseId, ReportPeriod $period): array
    {
        $events = [
            'course_opened', 'sample_started', 'sample_completed',
            'paywall_viewed', 'earn_tasks_opened', ...ProductEvent::CHECKOUT_TRANSITIONS,
            'project_submitted', 'project_passed', 'certificate_issued',
        ];

        $counts = $this->activityScope($courseId, $period)
            ->whereIn('event_name', array_diff($events, ['project_submitted', 'project_passed', 'certificate_issued']))
            ->selectRaw('event_name, COUNT(*) as total, COUNT(DISTINCT actor_key) as unique_actors')
            ->groupBy('event_name')
            ->toBase()->get()->keyBy('event_name');

        $projects = ProjectSubmission::query()->when($courseId !== null, fn (Builder $query) => $query
            ->where(function (Builder $scope) use ($courseId): void {
                $scope->where('evaluation_snapshot->course_id', $courseId)
                    ->orWhere(fn (Builder $legacy) => $legacy->whereNull('evaluation_snapshot->course_id')
                        ->whereHas('project.section', fn (Builder $section) => $section->where('course_id', $courseId)));
            }));
        $certificates = Certificate::query()->when($courseId !== null, fn (Builder $query) => $query->where('course_id', $courseId))
            ->whereNotNull('image_path')->whereNotIn('image_path', ['', 'pending']);
        foreach ([
            'project_submitted' => [$projects, 'submitted_at'],
            'project_passed' => [(clone $projects)->where('review_status', ProjectSubmission::STATUS_PASSED), 'reviewed_at'],
            'certificate_issued' => [$certificates, 'generated_at'],
        ] as $event => [$query, $date]) {
            $counts->put($event, $period->apply($query->whereNotNull($date), $date)->toBase()
                ->selectRaw('COUNT(*) AS total, COUNT(DISTINCT user_id) AS unique_actors')->first());
        }

        return collect($events)->map(function (string $event) use ($counts) {
            $row = $counts->get($event);

            return [
                'event' => $event,
                'total' => (int) ($row->total ?? 0),
                'unique_actors' => (int) ($row->unique_actors ?? 0),
            ];
        })->values()->all();
    }

    private function activityScope(?int $courseId, ReportPeriod $period): Builder
    {
        // Legacy client checkout events stay in raw telemetry. In reports,
        // each checkout transition must come from the committed server flow.
        return $this->eventScope($courseId, $period)
            ->where(fn (Builder $query) => $query
                ->whereNotIn('event_name', ProductEvent::CHECKOUT_TRANSITIONS)
                ->orWhere('source', ProductEvent::SOURCE_SERVER));
    }

    /** @return Collection<int, array{date:string,actors:int}> */
    private function acquisitionCohorts(ReportPeriod $period, ?int $courseId): Collection
    {
        $firstSeen = ProductEvent::query()
            ->whereNotNull('actor_key')
            ->when($courseId, fn ($query) => $query->where('course_id', $courseId))
            ->selectRaw('actor_key, MIN(occurred_at) as first_seen')
            ->groupBy('actor_key');

        return $period->apply(DB::query()->fromSub($firstSeen, 'actor_first_seen'), 'first_seen')
            ->selectRaw('SUBSTR(CAST(first_seen AS CHAR(19)), 1, 16) AS utc_minute, COUNT(*) AS actors')
            ->groupBy('utc_minute')->orderBy('utc_minute')->get()
            ->groupBy(fn ($row): string => BusinessClock::format($row->utc_minute, 'Y-m-d'))
            ->map(fn (Collection $minutes, string $date): array => [
                'date' => $date,
                'actors' => (int) $minutes->sum('actors'),
            ])
            ->values();
    }

    private function eventScope(?int $courseId, ReportPeriod $period): Builder
    {
        return $period->apply(ProductEvent::query(), 'occurred_at')
            ->when($courseId, fn ($query) => $query->where('course_id', $courseId));
    }

    private function quality(?int $courseId, ReportPeriod $period): array
    {
        $totals = $this->eventScope($courseId, $period)->selectRaw(
            'COUNT(*) as events, COUNT(DISTINCT actor_key) as actors, '
            .'COUNT(DISTINCT session_key) as sessions, '
            .'SUM(CASE WHEN user_id IS NULL THEN 1 ELSE 0 END) as anonymous_events, '
            .'SUM(CASE WHEN campaign_key IS NOT NULL THEN 1 ELSE 0 END) as campaign_events, '
            .'MAX(received_at) as last_received_at'
        )->first();

        return [
            'events' => (int) ($totals?->events ?? 0),
            'actors' => (int) ($totals?->actors ?? 0),
            'sessions' => (int) ($totals?->sessions ?? 0),
            'anonymous_events' => (int) ($totals?->anonymous_events ?? 0),
            'campaign_events' => (int) ($totals?->campaign_events ?? 0),
            'last_received_at' => $totals?->last_received_at,
        ];
    }
}
