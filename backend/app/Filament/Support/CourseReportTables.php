<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Services\CourseCostReportService;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;

final class CourseReportTables
{
    public static function forCourse(HasSchemas $owner, array $report): array
    {
        $money = CommercialReportSchema::money(...);
        $table = static function (string $name, array $columns, Collection $rows) use ($owner): Schema {
            return Schema::make($owner)->components([
                RepeatableEntry::make($name)->hiddenLabel()->state($rows->values()->all())
                    ->table(array_map(TableColumn::make(...), array_values($columns)))
                    ->schema(array_map(fn (string $key): TextEntry => TextEntry::make($key)->label($columns[$key])->hiddenLabel(), array_keys($columns))),
            ]);
        };

        $channels = collect($report['cash_channel_breakdown'])->map(static function (array $row) use ($money): array {
            $net = $row['net_complete'] ? $money($row['net_known_egp']) : ($row['net_known_egp'] > 0 ? $money($row['net_known_egp']).' مؤكد جزئيًا' : 'بانتظار التسوية');

            return [
                'label' => $row['label'], 'coins' => number_format($row['paid_coins']),
                'gross' => $money($row['gross_egp']), 'estimate' => $money($row['estimated_gross_egp']),
                'net' => self::cell($net, warning: ! $row['net_complete'] && $row['net_known_egp'] <= 0),
                'pending' => self::cell($money($row['pending_settlement_egp']), collect($row['foreign_currency_amounts'])
                    ->map(fn ($amount, $currency) => $currency.' '.number_format($amount, 2))->values()->all()),
            ];
        });
        $services = collect($report['service_breakdown'])->map(fn (array $row) => [
            'label' => $row['label'], 'actual' => $row['actual_egp'] === null ? 'غير مكتملة' : $money($row['actual_egp']),
        ]);
        $plans = collect($report['plan_breakdown'])->map(static function (array $row) use ($money): array {
            $metrics = $row['period_metrics'];
            $count = static fn ($value, $empty = 'غير متاح') => $value === null ? $empty : number_format($value);
            $metric = static fn (string $key, string $display, array $notes = []) => self::cell($display, $notes, $row['comparisons'][$key], lowerIsBetter: $key === 'ai_cost_usd');

            return [
                'name' => self::cell($row['plan_name'], $row['historical_attribution_complete'] ? [] : ['بعض البيانات التاريخية غير مكتملة']),
                'active' => number_format($row['active_students']),
                'students' => $metric('students', $count($metrics['students'])),
                'gross' => $metric('cash_gross_egp', $metrics['cash_gross_egp'] === null ? 'غير متاح' : $money($metrics['cash_gross_egp']), [
                    $count($metrics['paid_coins'], '—').' عملة مشتراة', $count($metrics['reward_coins'], '—').' عملة مكافآت',
                ]),
                'net' => $metric('cash_net_egp', $metrics['cash_net_egp'] === null ? 'بانتظار الاكتمال' : $money($metrics['cash_net_egp'])),
                'requests' => $metric('ai_requests', $count($metrics['ai_requests'])),
                'cost' => $metric('ai_cost_usd', $metrics['ai_cost_usd'] === null ? 'بانتظار الاكتمال' : CommercialReportSchema::usd($metrics['ai_cost_usd'], true)),
            ];
        });

        return [
            'students' => $table('students', [
                'student' => 'الطالب', 'status' => 'الحالة', 'source' => 'المصدر', 'plan' => 'الفئة الحالية',
                'contract' => 'سعر العقد', 'paid' => 'المدفوع فعليًا', 'allocation' => 'التوزيع', 'gross' => 'قناة الشحن والإجمالي',
                'net' => 'الصافي', 'usage' => 'الاستهلاك', 'cost' => 'تكلفة الخدمات', 'rate' => 'نسبة التكلفة', 'margin' => 'الهامش',
            ], $report['student_rows']->getCollection()->map(self::studentRow(...))),
            'channels' => $table('channels', ['label' => 'القناة', 'coins' => 'عملات صُرفت', 'gross' => 'الإجمالي المؤكد', 'estimate' => 'تقدير الكتالوج', 'net' => 'الصافي المؤكد', 'pending' => 'بانتظار التسوية'], $channels),
            'services' => $table('services', ['label' => 'الخدمة', 'actual' => 'القيمة المؤكدة بالجنيه'], $services),
            'plans' => $table('plans', ['name' => 'الفئة', 'active' => 'نشطون حاليًا', 'students' => 'اشتروا في الفترة', 'gross' => 'نقد منسوب', 'net' => 'صافي مؤكد', 'requests' => 'ردود مكتملة', 'cost' => 'تكلفة OpenRouter'], $plans),
        ];
    }

    private static function studentRow(array $row): array
    {
        $money = CommercialReportSchema::money(...);
        $coins = fn ($amount) => number_format($amount).' عملة';
        $discount = array_filter([
            $row['discount_coins'] > 0 ? 'خصم '.$coins($row['discount_coins']) : null,
            $row['discount_egp'] > 0 ? 'خصم '.$money($row['discount_egp']) : null,
            ...$row['coupon_codes'],
        ]);
        $allocation = [number_format($row['reward_coins']).' مكافآت'];
        if (! $row['coin_allocation_complete']) {
            $allocation[] = 'ربط الدفتر غير مكتمل';
        }
        $gross = $row['cash_estimated_gross_egp'] > 0 ? [$money($row['cash_estimated_gross_egp']).' تقديري'] : [];
        foreach ($row['cash_channels'] as $channel) {
            $gross[] = $channel['label'].' · '.$coins($channel['paid_coins']);
        }
        $net = $row['cash_net_complete'] ? $money($row['cash_net_known_egp']) : ($row['cash_net_known_egp'] > 0 ? $money($row['cash_net_known_egp']).' مؤكدة جزئيًا' : 'بانتظار التسوية');
        $confirmedUsd = static function ($amount, bool $complete): string {
            if (! $complete && $amount <= 0) {
                return 'بانتظار التأكيد';
            }

            return '$'.number_format($amount, 6).($complete ? '' : ' مؤكد جزئيًا');
        };
        $usage = [];
        foreach ($row['ai_by_feature'] ?? [] as $feature => $amount) {
            $usage[] = implode(' · ', [
                CourseCostReportService::aiFeatureLabels()[$feature] ?? $feature,
                number_format($amount['delivered_requests']).' مكتمل', number_format($amount['unanswered_requests']).' بلا نتيجة',
                $confirmedUsd($amount['cost_usd'], $amount['cost_complete']),
            ]);
        }
        $usage[] = $confirmedUsd($row['ai_cost_usd'], $row['ai_cost_complete']).' · '.number_format($row['playback_minutes']).' دقيقة';

        return [
            'student' => self::cell($row['user']?->name ?? 'مستخدم محذوف', array_filter([$row['user']?->email])),
            'status' => $row['is_active'] ? 'نشط' : 'غير نشط',
            'source' => self::cell($row['source_label'], $row['access_codes'] ? [implode(' · ', $row['access_codes'])] : []),
            'plan' => $row['plan_name'], 'contract' => $row['contract_price_coins'] === null ? 'قديم' : $coins($row['contract_price_coins']),
            'paid' => self::cell($coins($row['total_coins']), $discount),
            'allocation' => self::cell(number_format($row['paid_coins']).' مشتراة', $allocation),
            'gross' => self::cell($money($row['cash_gross_egp']), $gross),
            'net' => self::cell($net, warning: ! $row['cash_net_complete'] && $row['cash_net_known_egp'] <= 0),
            'usage' => self::cell(number_format($row['ai_requests']).' طلب AI · '.number_format($row['ai_tokens']).' توكن', $usage),
            'cost' => new HtmlString(view('admin.reports.student-service-cost', compact('row'))->render()),
            'rate' => $row['cost_to_net_revenue_percentage'] === null ? '—' : CommercialReportSchema::percent($row['cost_to_net_revenue_percentage']),
            'margin' => $row['contribution_margin_egp'] === null ? '—' : $money($row['contribution_margin_egp']),
        ];
    }

    private static function cell(string $value, array $notes = [], ?array $change = null, bool $warning = false, bool $lowerIsBetter = false): HtmlString
    {
        return new HtmlString(view('admin.reports.metric', compact('value', 'notes', 'change', 'warning', 'lowerIsBetter'))->render());
    }
}
