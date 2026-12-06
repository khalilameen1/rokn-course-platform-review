<?php

declare(strict_types=1);

namespace App\Filament\Support;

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
            'channels' => $table('channels', ['label' => 'القناة', 'coins' => 'عملات صُرفت', 'gross' => 'الإجمالي المؤكد', 'estimate' => 'تقدير الكتالوج', 'net' => 'الصافي المؤكد', 'pending' => 'بانتظار التسوية'], $channels),
            'services' => $table('services', ['label' => 'الخدمة', 'actual' => 'القيمة المؤكدة بالجنيه'], $services),
            'plans' => $table('plans', ['name' => 'الفئة', 'active' => 'نشطون حاليًا', 'students' => 'اشتروا في الفترة', 'gross' => 'نقد منسوب', 'net' => 'صافي مؤكد', 'requests' => 'ردود مكتملة', 'cost' => 'تكلفة OpenRouter'], $plans),
        ];
    }

    private static function cell(string $value, array $notes = [], ?array $change = null, bool $warning = false, bool $lowerIsBetter = false): HtmlString
    {
        return new HtmlString(view('admin.reports.metric', compact('value', 'notes', 'change', 'warning', 'lowerIsBetter'))->render());
    }
}
