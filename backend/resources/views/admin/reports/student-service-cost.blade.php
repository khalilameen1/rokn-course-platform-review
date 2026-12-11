{{ $row['service_cost_actual_egp'] === null ? 'غير مكتملة' : number_format($row['service_cost_actual_egp'], 2).' ج.م' }}
@if($row['ai_failed_requests'])<br><small class="text-warning">{{ number_format($row['ai_failed_requests']) }} طلب AI فاشل</small>@endif
<details><summary><small>تفصيل الخدمات</small></summary>@foreach(\App\Services\CourseCostReportService::serviceLabels() as $key => $label)<div><small>{{ $label }}: {{ ($row['actual_cost_by_service_egp'][$key] ?? null) === null ? 'ناقص' : number_format($row['actual_cost_by_service_egp'][$key], 2).' ج.م' }}</small></div>@endforeach</details>
