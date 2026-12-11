<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AiUsageEvent;
use App\Models\Course;
use App\Models\Order;
use App\Support\CsvCell;
use App\Support\CsvDownload;
use App\Support\ReportPeriod;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\StreamedResponse;

final readonly class AdminCourseReportService
{
    public function __construct(
        private CourseCommercialReportService $commercialReports,
        private CourseFinancialLedgerReportService $financialLedger,
        private CourseCashAttributionService $cashAttribution,
        private CourseRevisionResolver $revisionResolver,
        private AiUsageReportService $usage,
    ) {}

    public function csv(Course $course, ReportPeriod $period): StreamedResponse
    {
        $course = $this->revisionResolver->canonicalFor($course);
        $services = CourseCostReportService::serviceLabels();

        $headings = [
            'الطالب', 'البريد', 'الحالة', 'مصدر الإتاحة', 'الفئة', 'سعر العقد بالعملات',
            'إجمالي العملات', 'خصم العملات', 'أكواد الخصم', 'أكواد الإتاحة والمنح',
            'عملات مشتراة', 'عملات مكافآت', 'إجمالي نقدي مؤكد منسوب',
            'حالة ربط دفتر العملات', 'إجمالي تقديري بسعر الكتالوج', 'حالة الإجمالي',
            'قنوات الشحن', 'صافي بوابات الدفع', 'حالة التسوية', 'طلبات AI',
            'طلبات AI فاشلة', 'طلبات AI بانتظار تكلفة المزود', 'حالة تكلفة AI',
            'توكنات AI', 'تكلفة AI بالدولار', 'دقائق المشاهدة', 'GB مشاهدة مقدرة',
            'تكلفة الخدمات الفعلية بالجنيه',
            'هامش المساهمة الفعلي', 'نسبة التكلفة من الصافي',
            'نسبة هامش المساهمة',
            ...array_map(fn (string $label): string => "تكلفة {$label}", $services),
            'الخصم بالجنيه',
        ];

        return response()->streamDownload(function () use ($course, $period, $headings, $services): void {
            $csv = CsvDownload::open();
            $csv->insertOne($headings);
            $this->commercialReports->eachExportRow($course, $period, function (array $row) use ($csv, $services): void {
                $csv->insertOne($this->csvRow($row, $services));
            });
        }, "course-{$course->id}-commercial-report.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function csvRow(array $row, array $services): array
    {
        return CsvCell::row([
            $row['user']?->name ?? 'مستخدم محذوف',
            $row['user']?->email,
            $row['is_active'] ? 'نشط' : 'غير نشط',
            $row['source_label'],
            $row['plan_name'],
            $row['contract_price_coins'],
            $row['total_coins'],
            $row['discount_coins'],
            implode(' | ', $row['coupon_codes']),
            implode(' | ', $row['access_codes']),
            $row['paid_coins'],
            $row['reward_coins'],
            $row['cash_gross_egp'],
            $row['coin_allocation_complete'] ? 'مكتمل' : 'غير مكتمل',
            $row['cash_estimated_gross_egp'],
            $row['cash_gross_complete'] ? 'مؤكد' : 'جزئي أو تقديري',
            collect($row['cash_channels'])->map(
                fn (array $channel): string => $channel['label'].' ('.number_format($channel['paid_coins']).' عملة)'
            )->implode(' | '),
            $row['cash_net_known_egp'],
            $row['cash_net_complete'] ? 'مكتملة' : 'غير مكتملة',
            $row['ai_requests'],
            $row['ai_failed_requests'],
            $row['ai_estimated_requests'],
            $row['ai_cost_complete'] ? 'مؤكدة من المزود' : 'بانتظار تكلفة المزود',
            $row['ai_tokens'],
            $row['ai_cost_usd'],
            $row['playback_minutes'],
            $row['playback_gb_estimated'],
            $row['service_cost_actual_egp'],
            $row['contribution_margin_egp'],
            $row['cost_to_net_revenue_percentage'],
            $row['contribution_margin_percentage'],
            ...array_map(
                fn (string $key) => $row['actual_cost_by_service_egp'][$key] ?? null,
                array_keys($services)
            ),
            $row['discount_egp'],
        ]);
    }

    public function accessPlanStats(Course $course, ?ReportPeriod $period = null): Collection
    {
        $course = $this->revisionResolver->canonicalFor($course);
        $period ??= ReportPeriod::fromKey('all');
        $salesOrders = Order::query()
            ->where('course_id', $course->id)
            ->whereNotNull('access_plan_id')
            ->whereIn('payment_method', Order::COURSE_SALE_METHODS)
            ->financiallyEffective()
            ->where(fn ($query) => $query->whereNull('gateway_settlement_status')->orWhere('gateway_settlement_status', '!=', 'test_purchase'))
            ->with('accessPlan');
        $salesOrders = $period->apply($salesOrders, 'approved_at')->get();
        $allocations = $this->financialLedger->allocationsForOrders($salesOrders);
        $cashSources = $this->cashAttribution->allocationsFor($salesOrders);
        $sales = $salesOrders->groupBy(function (Order $order): string {
            $snapshot = is_array($order->access_plan_snapshot) ? $order->access_plan_snapshot : [];

            return (string) ($snapshot['code'] ?? $order->accessPlan?->code ?? '');
        })->map(function (Collection $orders) use ($allocations, $cashSources): array {
            $cash = $this->cashAttribution->forOrders($orders, $cashSources, $allocations);
            $sum = fn (string $key): int => (int) $orders->sum(
                fn (Order $order): int => (int) data_get($allocations->get((int) $order->id), $key, 0)
            );

            return [
                'sales_count' => $orders->count(),
                'cash_gross_egp' => $cash['cash_gross_egp'],
                'cash_net_known_egp' => $cash['cash_net_known_egp'],
                'cash_net_complete' => $cash['cash_net_complete'],
                'total_coins' => $sum('total_coins'),
                'paid_coins' => $sum('paid_coins'),
                'reward_coins' => $sum('reward_coins'),
                'incomplete_orders' => $orders->filter(
                    fn (Order $order): bool => ! (bool) data_get(
                        $allocations->get((int) $order->id),
                        'complete',
                        false
                    )
                )->count(),
            ];
        });

        $usage = $this->usage->byPlanFeature($period, (int) $course->id);
        $features = array_keys(CourseCostReportService::aiFeatureLabels());

        return $course->accessPlans->mapWithKeys(fn ($plan) => [
            $plan->code => [
                'sales_count' => (int) data_get($sales->get($plan->code), 'sales_count', 0),
                'cash_gross_egp' => (float) data_get($sales->get($plan->code), 'cash_gross_egp', 0),
                'cash_net_known_egp' => (float) data_get($sales->get($plan->code), 'cash_net_known_egp', 0),
                'cash_net_complete' => (bool) data_get($sales->get($plan->code), 'cash_net_complete', true),
                'total_coins' => (int) data_get($sales->get($plan->code), 'total_coins', 0),
                'paid_coins' => (int) data_get($sales->get($plan->code), 'paid_coins', 0),
                'reward_coins' => (int) data_get($sales->get($plan->code), 'reward_coins', 0),
                'incomplete_orders' => (int) data_get($sales->get($plan->code), 'incomplete_orders', 0),
                'chat_requests' => (int) ($usage->get($plan->code.':course_chat')['completed_requests'] ?? 0),
                'chat_unanswered_requests' => (int) ($usage->get($plan->code.':course_chat')['unanswered_requests'] ?? 0),
                'chat_tokens' => (int) ($usage->get($plan->code.':course_chat')['tokens'] ?? 0),
                'chat_cost_usd' => (float) ($usage->get($plan->code.':course_chat')['cost_usd'] ?? 0),
                'review_requests' => (int) ($usage->get($plan->code.':'.AiUsageEvent::FEATURE_PROJECT_REVIEW)['completed_requests'] ?? 0),
                'review_unanswered_requests' => (int) ($usage->get($plan->code.':'.AiUsageEvent::FEATURE_PROJECT_REVIEW)['unanswered_requests'] ?? 0),
                'review_tokens' => (int) ($usage->get($plan->code.':'.AiUsageEvent::FEATURE_PROJECT_REVIEW)['tokens'] ?? 0),
                'review_cost_usd' => (float) ($usage->get($plan->code.':'.AiUsageEvent::FEATURE_PROJECT_REVIEW)['cost_usd'] ?? 0),
                'project_requests' => (int) ($usage->get($plan->code.':project_feedback')['completed_requests'] ?? 0),
                'project_unanswered_requests' => (int) ($usage->get($plan->code.':project_feedback')['unanswered_requests'] ?? 0),
                'project_tokens' => (int) ($usage->get($plan->code.':project_feedback')['tokens'] ?? 0),
                'project_cost_usd' => (float) ($usage->get($plan->code.':project_feedback')['cost_usd'] ?? 0),
                'followup_requests' => (int) ($usage->get($plan->code.':project_followup')['completed_requests'] ?? 0),
                'followup_unanswered_requests' => (int) ($usage->get($plan->code.':project_followup')['unanswered_requests'] ?? 0),
                'followup_tokens' => (int) ($usage->get($plan->code.':project_followup')['tokens'] ?? 0),
                'followup_cost_usd' => (float) ($usage->get($plan->code.':project_followup')['cost_usd'] ?? 0),
                'estimated_cost_requests' => (int) collect($features)->sum(
                    fn (string $feature): int => (int) ($usage->get($plan->code.':'.$feature)['estimated_cost_requests'] ?? 0)
                ),
                'total_unanswered_requests' => (int) collect($features)->sum(
                    fn (string $feature): int => (int) ($usage->get($plan->code.':'.$feature)['unanswered_requests'] ?? 0)
                ),
            ],
        ]);
    }
}
