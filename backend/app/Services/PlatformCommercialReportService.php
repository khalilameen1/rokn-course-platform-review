<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Course;
use App\Models\CourseEnrollment;
use App\Models\User;
use App\Support\AdminStudentSearch;
use App\Support\Money;
use App\Support\ReportPeriod;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Platform-wide unit economics assembled from the same auditable course ledger. */
final readonly class PlatformCommercialReportService
{
    public const SEARCH_LENGTH = 160;

    public const PLAN_FILTER_LENGTH = 100;

    private const LEGACY_PLAN = 'legacy';

    public function __construct(
        private CourseCommercialReportService $courses,
        private CommercialLearnerSummaryService $summaries,
        private AiUsageReportService $ai,
        private ProviderInvoiceReportService $invoices,
        private AdminContentInventoryReadService $inventory,
        private CourseRevisionResolver $revisions,
    ) {}

    /** @param array<string, mixed> $filters @return array<string, mixed> */
    public function report(array $filters = []): array
    {
        $report = $this->overview($filters);
        $users = $this->identities($report['rows']->pluck('user_id')->unique());
        $report['student_rows'] = $this->studentDetails($report['rows'], $report['notification_usage'], $users)->values();
        $report['rows'] = $report['rows']->map(fn (array $row): array => $row + ['user' => $users->get($row['user_id'])]);
        unset($report['notification_usage']);

        return $report;
    }

    /** Every enrollment for one student stays in the same batch, including across courses. */
    public function eachExportStudent(array $filters, ReportPeriod $period, callable $write): void
    {
        DB::transaction(function () use ($filters, $period, $write): void {
            $courseId = $this->reportCourseId($filters);
            $search = trim((string) ($filters['q'] ?? ''));
            $matchingCourses = $this->matchingCourseIds($courseId, $search);
            $enrollments = CourseEnrollment::query()->toBase()
                ->whereIn('course_id', $this->reportCourses($courseId)->select('id'));
            (clone $enrollments)->select('user_id')->distinct()->chunkById(250, function (Collection $batch) use (
                $filters, $period, $enrollments, $write, $courseId, $search, $matchingCourses
            ): void {
                $ids = $batch->pluck('user_id');
                $matchingStudents = $this->matchingStudentIds($search, User::withTrashed()->whereIntegerInRaw('users.id', $ids));
                $byCourse = (clone $enrollments)->whereIntegerInRaw('user_id', $ids)
                    ->get(['id', 'course_id'])->groupBy('course_id');
                $courses = $this->reportCourses($courseId)->whereIntegerInRaw('id', $byCourse->keys())
                    ->orderBy('name_ar')->orderBy('id')->get(['id', 'name_ar', 'name_en', 'deleted_at']);
                $rows = collect();
                foreach ($courses as $course) {
                    $facts = $this->courses->exportFacts($course, $period, $byCourse[$course->id]->pluck('id'));
                    $facts = $facts->map(fn (array $row): array => $row + ['course_name' => (string) $course->title]);
                    foreach ($this->filterRows($facts, $filters, $matchingCourses->has($course->id), $matchingStudents) as $row) {
                        $rows->push($row);
                    }
                }
                if ($rows->isNotEmpty()) {
                    $matched = $rows->pluck('user_id')->unique()->values();
                    $this->studentDetails($rows, $this->notificationUsage($matched, $period), $this->identities($matched))->each($write);
                }
            }, 'user_id');
        });
    }

    /** Global calculations are independent of the visible table page. */
    public function overview(array $filters = []): array
    {
        $period = ReportPeriod::fromKey((string) ($filters['period'] ?? 'all'));
        $courseId = $this->reportCourseId($filters);
        $search = trim((string) ($filters['q'] ?? ''));
        $matchingCourses = $this->matchingCourseIds($courseId, $search);
        $matchingStudents = $this->matchingStudentIds($search, User::withTrashed()->whereIn('users.id',
            CourseEnrollment::query()->select('user_id')->whereIn('course_id', $this->reportCourses($courseId)->select('courses.id'))
        ));
        $previous = $period->previous();
        $prior = $previous ? $this->build($filters, $previous, $courseId, $matchingCourses, $matchingStudents, comparisonsOnly: true) : null;
        $current = $this->build($filters, $period, $courseId, $matchingCourses, $matchingStudents);
        $current['comparisons'] = collect(['gross_egp', 'net_egp', 'ai_cost_usd', 'service_cost_egp', 'margin_egp'])
            ->mapWithKeys(function (string $key) use ($current, $prior): array {
                $value = $current[$key];
                $previousValue = $prior[$key] ?? null;
                if ($key === 'ai_cost_usd') {
                    if (! $current['ai_cost_complete']) {
                        $value = null;
                    }
                    if (! ($prior['ai_cost_complete'] ?? false)) {
                        $previousValue = null;
                    }
                }
                if ($key === 'gross_egp') {
                    $value = $current['cash_gross_complete'] ? $value : null;
                    $previousValue = ($prior['cash_gross_complete'] ?? false) ? $previousValue : null;
                }
                if (in_array($key, ['net_egp', 'margin_egp'], true)) {
                    if (! $current['coin_allocation_complete']) {
                        $value = null;
                    }
                    if (! ($prior['coin_allocation_complete'] ?? false)) {
                        $previousValue = null;
                    }
                }

                return [$key => ReportPeriod::compare($value, $previousValue)];
            })->all();
        $current['plan_breakdown'] = $current['plan_breakdown']->map(function (array $plan, string $code) use ($prior): array {
            $previous = $prior === null ? [] : ($prior['plan_breakdown']->get($code)['period_metrics'] ?? []);
            $plan['comparisons'] = collect($plan['period_metrics'])->mapWithKeys(fn ($value, string $key): array => [
                $key => ReportPeriod::compare($value, $previous[$key] ?? null),
            ])->all();

            return $plan;
        });
        $priorCourses = $prior === null ? collect() : $prior['course_breakdown']->keyBy('course_id');
        $current['course_breakdown'] = $current['course_breakdown']->map(function (array $course) use ($priorCourses): array {
            $previous = $priorCourses->get($course['course_id']);
            $course['comparisons'] = ['cash_net_egp' => ReportPeriod::compare(
                $course['coin_allocation_complete'] ? $course['net_egp'] : null,
                ($previous['coin_allocation_complete'] ?? false) ? $previous['net_egp'] : null,
            )];

            return $course;
        });

        return $current;
    }

    public function studentPage(array $overview, int $page, int $perPage): LengthAwarePaginator
    {
        $facts = $overview['rows'];
        $query = CourseEnrollment::query()->toBase()->select('user_id')->distinct()
            ->whereIntegerInRaw('course_id', $overview['course_breakdown']->pluck('course_id'));
        if ($overview['cohort_filter']) {
            $query->whereIntegerInRaw('user_id', $facts->pluck('user_id')->unique());
        }
        // Invoice-backed service costs are unassigned at student level. Use a
        // stable identity order for ties and for the corresponding CSV export.
        $students = $query->orderBy('user_id')->paginate($perPage, ['user_id'], 'page', $page, $overview['unique_students']);
        $ids = $students->getCollection()->pluck('user_id');
        $visible = $ids->flip();
        $details = $this->studentDetails(
            $facts->filter(fn (array $row): bool => $visible->has($row['user_id'])),
            $overview['notification_usage'],
            $this->identities($ids),
        );

        return $students->setCollection($details);
    }

    private function identities(Collection $ids): Collection
    {
        return User::withTrashed()->whereIntegerInRaw('id', $ids)->get()->keyBy('id');
    }

    private function studentDetails(Collection $rows, Collection $notificationUsage, Collection $users): Collection
    {
        return $rows->groupBy('user_id')->sortKeys()
            ->map(function (Collection $userRows, int $userId) use ($notificationUsage, $users): array {
                $push = $notificationUsage->get($userId, $this->emptyNotificationUsage());

                return $this->summaries->forRows($userRows) + [
                    'user_id' => $userId,
                    'user' => $users->get($userId),
                    'active_courses' => $userRows->where('is_active', true)->count(),
                    'courses' => $userRows->pluck('course_name')->filter()->unique()->values(),
                    'plans' => $userRows->pluck('plan_name')->filter()->unique()->values(),
                    'sources' => $userRows->pluck('source_label')->filter()->unique()->values(),
                    'payment_channels' => $userRows
                        ->flatMap(fn (array $row): array => collect($row['cash_channels'] ?? [])
                            ->pluck('label')
                            ->all())
                        ->filter()
                        ->unique()
                        ->values(),
                    'actual_cost_by_service_egp' => $this->sumServiceMaps(
                        $userRows,
                        'actual_cost_by_service_egp'
                    ),
                    'cost_with_estimates_by_service_egp' => $this->sumServiceMaps(
                        $userRows,
                        'cost_with_estimates_by_service_egp'
                    ),
                    'in_app_notifications' => (int) $push['in_app_notifications'],
                    'read_notifications' => (int) $push['read_notifications'],
                    'push_attempts' => (int) $push['push_attempts'],
                    'push_provider_accepted' => (int) $push['push_provider_accepted'],
                    'push_provider_acceptance_rate_percentage' => (int) $push['push_attempts'] > 0
                        ? round(((int) $push['push_provider_accepted'] / (int) $push['push_attempts']) * 100, 2)
                        : null,
                ];
            });
    }

    private function reportCourseId(array $filters): ?int
    {
        return empty($filters['course_id']) ? null : $this->revisions->reportingIdFor((int) $filters['course_id']);
    }

    /** @return Builder<Course> */
    private function reportCourses(?int $courseId): Builder
    {
        // Retired canonical courses keep their revenue and cost history.
        return $this->inventory->courses()->withTrashed()
            ->when($courseId !== null, fn ($query) => $query->whereKey($courseId));
    }

    /** @return Collection<int, int> */
    private function matchingCourseIds(?int $courseId, string $search): Collection
    {
        return $search === '' ? collect()
            : $this->reportCourses($courseId)->nameContains($search)->pluck('courses.id')->flip();
    }

    /**
     * @param  Builder<User>  $users
     * @return Collection<int, int>
     */
    private function matchingStudentIds(string $search, Builder $users): Collection
    {
        if ($search === '') {
            return collect();
        }
        AdminStudentSearch::nameOrEmailContains($users, $search);

        return $users->pluck('users.id')->flip();
    }

    private function build(
        array $filters,
        ReportPeriod $period,
        ?int $courseId,
        Collection $matchingCourses,
        Collection $matchingStudents,
        bool $comparisonsOnly = false
    ): array {
        $courseQuery = $this->reportCourses($courseId)
            ->where(function ($query): void {
                $query->whereHas('enrollments')->orWhereHas('orders')
                    ->orWhereExists(fn ($events) => $events->selectRaw('1')->from('ai_usage_events')->whereColumn('course_id', 'courses.id'))
                    ->orWhereExists($this->invoices->finalInvoices()->selectRaw('1')
                        ->whereColumn('course_id', 'courses.id')->toBase());
            });
        $courseModels = $courseQuery
            ->orderBy('name_ar')
            ->get(['id', 'name_ar', 'name_en', 'deleted_at']);

        $rows = collect();
        $planOptions = [];
        $sourceOptions = [];
        $warnings = collect();
        $courseReports = collect();
        foreach ($courseModels as $course) {
            $courseReport = $this->courses->platformFacts($course, $period);
            $courseRows = $courseReport['rows'];
            unset($courseReport['rows']);
            $courseReports->put((int) $course->id, $courseReport);
            $warnings = $warnings->concat($courseReport['cost_warnings']);
            $facts = $courseRows->map(function (array $row) use ($course, &$planOptions, &$sourceOptions): array {
                $planOptions[$row['plan_code']] ??= ['code' => $row['plan_code'] ?: self::LEGACY_PLAN, 'name' => (string) $row['plan_name']];
                $sourceOptions[$row['source']] ??= ['code' => (string) $row['source'], 'name' => (string) $row['source_label']];
                $row['course_id'] = (int) $course->id;
                $row['course_name'] = (string) $course->title;
                $row['course_archived'] = $course->trashed();

                return $row;
            });
            foreach ($this->filterRows($facts, $filters, $matchingCourses->has($course->id), $matchingStudents) as $row) {
                $rows->push($row);
            }
        }

        $filterOptions = ['plans' => collect(array_values($planOptions)), 'sources' => collect(array_values($sourceOptions))];
        $rowsByCourse = $rows->groupBy('course_id');
        $summary = $this->summaries->forRows($rows);
        $cohort = collect(['plan', 'source', 'q'])->contains(fn (string $key): bool => trim((string) ($filters[$key] ?? '')) !== '');
        $invoiceReport = $cohort ? null : $this->invoices->summary($period, $courseId);
        $ai = $cohort ? null : $this->ai->summary($period, $courseId);
        if ($ai !== null) {
            $summary = array_replace($summary, [
                'ai_requests' => $ai['completed_requests'], 'ai_failed_requests' => $ai['failed_requests'],
                'ai_unanswered_requests' => $ai['unanswered_requests'], 'ai_tokens' => $ai['tokens'],
                'ai_cost_usd' => $ai['cost_usd'], 'ai_cost_complete' => $ai['cost_complete'],
                'ai_estimated_requests' => $ai['estimated_cost_requests'],
            ]);
            $complete = ProviderInvoiceReportService::costsComplete($invoiceReport, $ai['cost_egp']);
            $summary['service_cost_complete'] = $complete;
            $summary['service_cost_egp'] = $complete
                ? Money::ofEgp($ai['cost_egp'])->add($invoiceReport['known_total_egp'])->toFloat(4) : null;
        } else {
            $summary['service_cost_complete'] = false;
            $summary['service_cost_egp'] = null;
        }
        $summary['margin_egp'] = $summary['net_egp'] !== null && $summary['service_cost_egp'] !== null
            ? Money::ofEgp($summary['net_egp'])->sub($summary['service_cost_egp'])->toFloat(4) : null;
        // Historical tier metrics already use accepted order contracts in the
        // course report. Never redistribute them using today's enrollment tier.
        $planBreakdown = $courseReports->flatMap(fn (array $report) => $report['plan_breakdown']->values())
            ->groupBy('plan_code')->map(function (Collection $plans, string $code) use ($cohort, $rows, $comparisonsOnly): array {
                $metrics = collect(['cash_gross_egp', 'cash_net_egp', 'ai_requests', 'ai_tokens', 'ai_cost_usd'])
                    ->mapWithKeys(fn (string $key): array => [$key => $cohort || $plans->contains(
                        fn (array $plan): bool => ($plan['period_metrics'][$key] ?? null) === null
                    ) ? null : $plans->sum(fn (array $plan) => $plan['period_metrics'][$key])])->all();

                if ($comparisonsOnly) {
                    return ['period_metrics' => $metrics];
                }

                return array_replace($this->summaries->forRows($rows->where('plan_code', $code)), [
                    'plan_code' => $code, 'plan_name' => $plans->first()['plan_name'], 'period_metrics' => $metrics,
                    'service_cost_egp' => null, 'service_cost_complete' => false,
                    'average_cost_per_student_egp' => null, 'margin_egp' => null,
                ]);
            });

        $breakdowns = [
            'course_breakdown' => $courseModels->filter(fn (Course $course): bool => ! $cohort || $rowsByCourse->has((int) $course->id))->map(function (
                Course $course
            ) use ($courseReports, $cohort, $rowsByCourse, $comparisonsOnly): array {
                $courseRows = $rowsByCourse->get((int) $course->id, collect());
                $result = $this->summaries->forRows($courseRows);
                $courseReport = $courseReports->get((int) $course->id);
                if (! $cohort && ! $comparisonsOnly) {
                    $result['service_cost_egp'] = $courseReport['service_cost_actual_egp'];
                    $result['cost_to_net_revenue_percentage'] = $result['net_egp'] > 0 && $result['service_cost_egp'] !== null
                        ? round($result['service_cost_egp'] / $result['net_egp'] * 100, 2) : null;
                }

                return $result + [
                    'course_id' => (int) $course->id,
                    'course_name' => (string) $course->title,
                    'course_archived' => $course->trashed(),
                ];
            })->values(),
            'plan_breakdown' => $planBreakdown,
        ];
        if ($comparisonsOnly) {
            return $summary + $breakdowns;
        }

        $summary['cost_to_net_revenue_percentage'] = $summary['net_egp'] > 0 && $summary['service_cost_egp'] !== null
            ? round($summary['service_cost_egp'] / $summary['net_egp'] * 100, 2) : null;
        $summary['contribution_margin_percentage'] = $summary['net_egp'] > 0 && $summary['margin_egp'] !== null
            ? round($summary['margin_egp'] / $summary['net_egp'] * 100, 2) : null;
        $unsuccessfulRequests = $summary['ai_failed_requests'] + $summary['ai_unanswered_requests'];
        $aiAttempts = $summary['ai_requests'] + $unsuccessfulRequests;
        $summary['ai_failure_rate_percentage'] = $aiAttempts > 0
            ? round($unsuccessfulRequests / $aiAttempts * 100, 2) : null;
        $uniqueStudents = $rows->pluck('user_id')->unique()->count();
        $summary['average_net_per_student_egp'] = $uniqueStudents > 0
            && $summary['net_egp'] !== null
                ? Money::ofEgp($summary['net_egp'])->div($uniqueStudents)->toFloat()
                : null;
        // Recorded platform invoices are not evidence of individual learner costs.
        $summary['average_cost_per_student_egp'] = null;
        // Failed requests can carry provider charges without completed token totals.
        $summary['ai_cost_per_1000_tokens_usd'] = $summary['ai_cost_complete']
            && $summary['ai_failed_requests'] === 0 && (int) $summary['ai_tokens'] > 0
            ? round(((float) $summary['ai_cost_usd'] / (int) $summary['ai_tokens']) * 1000, 6)
            : null;
        $notificationUsage = $this->notificationUsage(
            $rows->pluck('user_id')->map(fn ($id): int => (int) $id), $period
        );
        $notificationTotals = [
            'in_app_notifications' => (int) $notificationUsage->sum('in_app_notifications'),
            'read_notifications' => (int) $notificationUsage->sum('read_notifications'),
            'push_attempts' => (int) $notificationUsage->sum('push_attempts'),
            'push_provider_accepted' => (int) $notificationUsage->sum('push_provider_accepted'),
        ];
        $summary += $notificationTotals;
        $summary['push_provider_acceptance_rate_percentage'] = $notificationTotals['push_attempts'] > 0
            ? round(($notificationTotals['push_provider_accepted'] / $notificationTotals['push_attempts']) * 100, 2)
            : null;
        $notificationTotals['push_provider_acceptance_rate_percentage']
            = $summary['push_provider_acceptance_rate_percentage'];
        $services = $this->serviceBreakdown($rows, $notificationTotals);
        if ($invoiceReport !== null) {
            $services = $services->map(function (array $service) use ($invoiceReport, $ai): array {
                $service['actual_egp'] = $service['key'] === 'openrouter' ? $ai['cost_egp']
                    : ($invoiceReport['services']->firstWhere('key', $service['key'])['actual_egp'] ?? null);
                if ($service['key'] === 'openrouter') {
                    $service = array_replace($service, ['requests' => $ai['completed_requests'],
                        'failed_requests' => $ai['failed_requests'], 'units' => $ai['tokens'], 'cost_usd' => $ai['cost_usd']]);
                }

                return $service;
            });
        }
        $serviceBreakdown = $services->map(function (array $service) use (
            $summary
        ): array {
            $service['share_of_actual_cost_percentage'] = $summary['service_cost_egp'] !== null
                && (float) $summary['service_cost_egp'] > 0
                && $service['actual_egp'] !== null
                    ? round(((float) $service['actual_egp'] / (float) $summary['service_cost_egp']) * 100, 2)
                    : null;

            return $service;
        });

        return $summary + $breakdowns + [
            'period' => $period,
            'provider_invoice_report' => $invoiceReport,
            'cohort_filter' => $cohort,
            'rows' => $rows,
            'notification_usage' => $notificationUsage,
            'unique_students' => $uniqueStudents,
            'enrollments' => $rows->count(),
            'active_enrollments' => $rows->where('is_active', true)->count(),
            'source_breakdown' => $rows->groupBy('source_label')->map(
                fn (Collection $sourceRows): array => $this->summaries->forRows($sourceRows)
            ),
            'service_breakdown' => $serviceBreakdown,
            'cost_warnings' => $warnings->filter()->unique()->values(),
            'filter_options' => $filterOptions,
        ];
    }

    /** @param Collection<int, covariant array<string, mixed>> $rows @param array<string, mixed> $filters */
    private function filterRows(Collection $rows, array $filters, bool $courseMatches, Collection $matchingStudents): Collection
    {
        $plan = trim((string) ($filters['plan'] ?? ''));
        $source = trim((string) ($filters['source'] ?? ''));
        $search = mb_strtolower(trim((string) ($filters['q'] ?? '')));

        return $rows
            ->when($plan !== '', fn (Collection $items) => $items->filter(
                fn (array $row): bool => ($row['plan_code'] ?: self::LEGACY_PLAN) === $plan
            ))
            ->when($source !== '', fn (Collection $items) => $items->where('source', $source))
            ->when($search !== '' && ! $courseMatches, fn (Collection $items) => $items->filter(
                fn (array $row): bool => $matchingStudents->has($row['user_id']) || str_contains(mb_strtolower((string) $row['plan_name']), $search)
            ))
            ->values();
    }

    /** @param Collection<int, array<string, mixed>> $rows @return Collection<string, float|null> */
    private function sumServiceMaps(Collection $rows, string $field): Collection
    {
        return collect(CourseCostReportService::serviceLabels())->map(function (
            string $_label,
            string $serviceKey
        ) use ($rows, $field): ?float {
            if ($rows->isEmpty() || $rows->contains(fn (array $row): bool => ($row[$field][$serviceKey] ?? null) === null
            )) {
                return null;
            }

            return Money::sum($rows->map(fn (array $row): mixed => $row[$field][$serviceKey] ?? 0))->toFloat(4);
        });
    }

    /** @param Collection<int, array<string, mixed>> $rows @return Collection<int, array<string, mixed>> */
    private function serviceBreakdown(Collection $rows, array $notificationTotals): Collection
    {
        $actual = $this->sumServiceMaps($rows, 'actual_cost_by_service_egp');
        $estimated = $this->sumServiceMaps($rows, 'cost_with_estimates_by_service_egp');

        return collect(CourseCostReportService::serviceLabels())->map(function (
            string $label,
            string $serviceKey
        ) use ($actual, $estimated, $rows, $notificationTotals): array {
            $result = [
                'key' => $serviceKey,
                'label' => $label,
                'actual_egp' => $actual->get($serviceKey),
                'with_estimates_egp' => $estimated->get($serviceKey),
            ];
            if ($serviceKey === CourseCostReportService::OPENROUTER_SERVICE) {
                $result += [
                    'requests' => (int) $rows->sum('ai_requests'),
                    'failed_requests' => (int) $rows->sum('ai_failed_requests'),
                    'units' => (int) $rows->sum('ai_tokens'),
                    'unit_label' => 'توكن',
                    'cost_usd' => round((float) $rows->sum('ai_cost_usd'), 6),
                ];
            } elseif ($serviceKey === 'bunny_delivery') {
                $result += [
                    'units' => round((float) $rows->sum('playback_gb_estimated'), 4),
                    'unit_label' => 'GB مشاهدة مقدرة',
                    'minutes' => round((float) $rows->sum('playback_minutes'), 2),
                ];
            } elseif ($serviceKey === 'notifications') {
                $result += $notificationTotals;
            }

            return $result;
        })->values();
    }

    /** @param Collection<int,int> $userIds @return Collection<int,array<string,int>> */
    private function notificationUsage(Collection $userIds, ReportPeriod $period): Collection
    {
        $userIds = $userIds->filter()->unique()->values();
        if ($userIds->isEmpty()) {
            return collect();
        }

        $base = DB::table('student_notifications')
            ->whereIn('user_id', $userIds)
            ->selectRaw('user_id, COUNT(*) as total')->groupBy('user_id');
        $result = $userIds->mapWithKeys(fn (int $id): array => [$id => $this->emptyNotificationUsage()]);
        foreach (['in_app_notifications' => 'created_at', 'read_notifications' => 'created_at',
            'push_attempts' => 'push_attempted_at', 'push_provider_accepted' => 'push_sent_at'] as $metric => $column) {
            $query = (clone $base)->whereNotNull($column);
            if ($metric === 'read_notifications') {
                $query->where('is_read', true);
            }
            foreach ($period->apply($query, $column)->get() as $row) {
                $result->put((int) $row->user_id, array_replace($result->get((int) $row->user_id), [$metric => (int) $row->total]));
            }
        }

        return $result;
    }

    /** @return array<string,int> */
    private function emptyNotificationUsage(): array
    {
        return [
            'in_app_notifications' => 0,
            'read_notifications' => 0,
            'push_attempts' => 0,
            'push_provider_accepted' => 0,
        ];
    }
}
