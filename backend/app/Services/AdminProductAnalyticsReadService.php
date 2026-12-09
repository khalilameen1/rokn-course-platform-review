<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Course;
use App\Models\CourseAuthoringRevision;
use App\Models\Order;
use App\Support\AdminStudentSearch;
use App\Support\ReportPeriod;
use Illuminate\Database\Eloquent\Builder;

/** One read-only analytics composition for both dashboard transports. */
final readonly class AdminProductAnalyticsReadService
{
    public function __construct(
        private ProductAnalyticsService $analytics,
        private PaymentChannelReportService $payments,
        private ProviderInvoiceReportService $invoices,
        private AdminContentInventoryReadService $inventory,
    ) {}

    /** @return array<string, mixed> */
    public function report(?int $courseId = null, string $periodKey = '30d', bool $includeFinance = false): array
    {
        $courseId = $this->canonicalCourseId($courseId);
        $period = ReportPeriod::fromKey($periodKey);
        // Package top-ups belong to the platform, not to the course on which
        // a learner happened to open checkout. Never relabel them as course cash.
        $paymentChannelReport = $includeFinance && $courseId === null
            ? $this->payments->summary(scope: $period->apply(Order::query(), 'approved_at'))
            : null;
        $previousPeriod = $period->previous();
        $previousPayments = $paymentChannelReport !== null && $previousPeriod !== null
            ? $this->payments->summary(scope: $previousPeriod->apply(Order::query(), 'approved_at'))
            : null;

        return [
            'analytics' => $this->analytics->overview($courseId, $period, $includeFinance),
            'includeFinance' => $includeFinance,
            'paymentChannelReport' => $paymentChannelReport,
            'paymentChanges' => [
                'gross' => ReportPeriod::compare(
                    ($paymentChannelReport['egp']['catalog_estimated_gross_count'] ?? 1) === 0
                        ? $paymentChannelReport['egp']['confirmed_gross_amount'] : null,
                    ($previousPayments['egp']['catalog_estimated_gross_count'] ?? 1) === 0
                        ? $previousPayments['egp']['confirmed_gross_amount'] : null
                ),
                'net' => ReportPeriod::compare(
                    ($paymentChannelReport['egp']['pending_settlement_count'] ?? 1) === 0
                        ? $paymentChannelReport['egp']['confirmed_net_amount'] : null,
                    ($previousPayments['egp']['pending_settlement_count'] ?? 1) === 0
                        ? $previousPayments['egp']['confirmed_net_amount'] : null
                ),
            ],
            'period' => $period,
            'invoiceReport' => $includeFinance && $courseId === null ? $this->invoices->summary($period) : null,
            'filters' => ['course_id' => $courseId, 'period' => $period->key],
        ];
    }

    /** @return array<int, string> */
    public function courseOptions(string $search = ''): array
    {
        $search = trim($search);
        $pattern = '%'.AdminStudentSearch::escape($search).'%';

        return $this->inventory->courses()->withTrashed()
            ->when($search !== '', fn (Builder $query) => $query->where(
                fn (Builder $name) => $name->whereRaw("name_ar LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("name_en LIKE ? ESCAPE '!'", [$pattern])
            ))
            ->orderBy('name_ar')->orderBy('id')->limit(50)
            ->get(['id', 'name_ar', 'name_en'])
            ->mapWithKeys(fn (Course $course): array => [$course->id => $course->name_ar ?: ($course->name_en ?? '')])
            ->all();
    }

    public function courseLabel(mixed $value): ?string
    {
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            return null;
        }

        $course = Course::withTrashed()->find($id, ['id', 'name_ar', 'name_en']);

        return $course?->name_ar ?: $course?->name_en;
    }

    public function canonicalCourseId(?int $id): ?int
    {
        if ($id === null) {
            return null;
        }
        // Reporting retains archived identities without granting authoring access.
        $canonical = (int) (CourseAuthoringRevision::query()->where('revision_course_id', $id)->value('canonical_course_id') ?: $id);

        return (int) Course::withTrashed()->findOrFail($canonical, ['id'])->id;
    }
}
