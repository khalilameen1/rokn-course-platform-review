<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Filament\Pages\CommercialReport;
use App\Filament\Resources\OperatingCostResource;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\OperatingCostIndexRequest;
use App\Http\Requests\Admin\OperatingCostReportRequest;
use App\Services\CourseCostReportService;
use App\Services\PlatformCommercialReportService;
use App\Support\CsvCell;
use App\Support\CsvDownload;
use App\Support\ReportPeriod;
use Illuminate\Http\RedirectResponse;

final class OperatingCostPoolController extends Controller
{
    public function index(OperatingCostIndexRequest $request): RedirectResponse
    {
        $filters = $request->validated();
        if ($request->filled('edit_cost')) {
            return redirect(OperatingCostResource::getUrl('edit', ['record' => (int) $request->input('edit_cost')]));
        }

        return redirect(OperatingCostResource::getUrl('index', ['filters' => [
            'service_key' => ['value' => $filters['service_key'] ?? null],
            'criteria' => array_intersect_key($filters, array_flip(['course_id', 'from', 'to'])),
        ]]));
    }

    public function report(OperatingCostReportRequest $request): RedirectResponse
    {
        $filters = $request->validated();

        return redirect(CommercialReport::getUrl(['filters' => ['period' => $filters['period'] ?? 'all'] + $filters]));
    }

    public function exportReport(OperatingCostReportRequest $request, PlatformCommercialReportService $reports)
    {
        $filters = $request->validated();
        $period = ReportPeriod::fromKey((string) ($filters['period'] ?? 'all'));
        $labels = CourseCostReportService::serviceLabels();

        return response()->streamDownload(function () use ($reports, $filters, $period, $labels): void {
            $csv = CsvDownload::open();
            $csv->insertOne(array_merge([
                'الفترة', 'الطالب', 'البريد', 'الكورسات', 'الباقات الحالية', 'مصادر الإتاحة الحالية', 'قنوات الشحن',
                'صافي الدخل', 'تكلفة الخدمات', 'هامش المساهمة', 'نسبة التكلفة للصافي',
                'حالة ربط دفتر العملات',
                'طلبات AI ناجحة', 'طلبات AI فاشلة', 'بلا نتيجة', 'نسبة فشل AI',
                'طلبات AI بانتظار تكلفة المزود', 'حالة تكلفة AI', 'تكلفة OpenRouter المؤكدة USD',
                'توكنات AI', 'دقائق الفيديو',
                'إشعارات داخل التطبيق', 'إشعارات مقروءة', 'محاولات Push', 'قبله مزود Push',
                'نسبة قبول مزود Push',
            ], array_map(fn (string $label): string => "تكلفة {$label}", $labels)));
            $reports->eachExportStudent($filters, $period, function (array $row) use ($csv, $labels, $period): void {
                $serviceCosts = collect($labels)->keys()->map(
                    fn (string $key) => $row['actual_cost_by_service_egp']->get($key)
                )->all();
                $csv->insertOne(CsvCell::row(array_merge([
                    $period->label(),
                    $row['user']->name ?? 'مستخدم محذوف',
                    $row['user']?->email,
                    $row['courses']->implode(' | '),
                    $row['plans']->implode(' | '),
                    $row['sources']->implode(' | '),
                    $row['payment_channels']->implode(' | '),
                    $row['net_egp'],
                    $row['service_cost_egp'],
                    $row['margin_egp'],
                    $row['cost_to_net_revenue_percentage'],
                    $row['coin_allocation_complete'] ? 'مكتمل' : 'غير مكتمل',
                    $row['ai_requests'],
                    $row['ai_failed_requests'],
                    $row['ai_unanswered_requests'],
                    $row['ai_failure_rate_percentage'],
                    $row['ai_estimated_requests'],
                    $row['ai_cost_complete'] ? 'مؤكدة من المزود' : 'تأكيد المزود غير مكتمل',
                    $row['ai_cost_usd'],
                    $row['ai_tokens'],
                    $row['playback_minutes'],
                    $row['in_app_notifications'],
                    $row['read_notifications'],
                    $row['push_attempts'],
                    $row['push_provider_accepted'],
                    $row['push_provider_acceptance_rate_percentage'],
                ], $serviceCosts)));
            });
        }, 'rokn-platform-unit-economics.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }
}
