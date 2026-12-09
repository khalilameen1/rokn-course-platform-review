@use('App\Filament\Support\CommercialReportSchema')
<div class="course-report-content">
    <form method="GET" action="{{ route('admin.courses.show', $reportCourse) }}#commercial-report" class="form-row align-items-end mb-3">
        <input type="hidden" name="tab" value="commercial-report">
        <div class="form-group col-md-4">@include('admin.reports.period-fields', ['period' => $reportPeriod])</div>
        <div class="form-group col-md-2"><button class="btn btn-primary" type="submit">تطبيق</button></div>
    </form>
    <p class="text-muted">{{ $reportPeriod->description() }}</p>
    @if($reportPeriod->previous())<p class="text-muted">مقارنة بـ {{ $reportPeriod->previous()->description() }}</p>@endif
    <div class="text-left mb-3">
        <a class="btn btn-outline-primary" href="{{ route('admin.courses.commercial-report.export', [$reportCourse, 'period' => $reportPeriod->key]) }}">
            <i class="fa fa-download ml-1"></i> تصدير كشف الطلاب والتكلفة CSV
        </a>
    </div>
    <div class="alert alert-info mb-3">
        المبلغ النقدي منسوب للكورس بنسبة العملات المدفوعة التي خرجت من كل باقة شحن فعلية.
        العملات الترحيبية والمكتسبة تظهر منفصلة ولا تُحسب دخلًا نقديًا.
    </div>
    @if(!$commercialReport['coin_allocation_complete'])
        <div class="alert alert-warning mb-3">
            توجد عمليات قديمة غير مرتبطة بدفتر العملات
            حُجبت قيمها بدل احتساب حقول غير قابلة للمراجعة
        </div>
    @endif

    {{ $reportSummary }}

    @if(!$commercialReport['cash_net_complete'] || !$commercialReport['cash_gross_complete'])
        <div class="alert alert-warning mt-3">
            لم تكتمل رسوم وصافي كل عمليات الشحن بعد
            ولن يخلط النظام العملات الأجنبية بالجنيه أو يحوّلها بسعر تخميني
            @foreach($commercialReport['cash_foreign_currency_exposure'] as $currency => $amount)
                <div>{{ $currency }} {{ number_format($amount, 2) }} بانتظار سعر تسوية موثق</div>
            @endforeach
        </div>
    @endif

    <div class="info-section mt-4">
        <h3 class="section-title"><i class="fa fa-credit-card ml-2"></i> النقد المنسوب حسب قناة الشحن</h3>
        @if(collect($commercialReport['cash_channel_breakdown'])->isEmpty())
            <p class="text-muted">لا يوجد تحصيل نقدي منسوب لهذا الكورس بعد.</p>
        @else
            {{ $reportTables['channels'] }}
        @endif
    </div>

    <div class="info-section mt-4">
        <h3 class="section-title"><i class="fa fa-server ml-2"></i> تكلفة كل خدمة</h3>
        {{ $reportTables['services'] }}
    </div>

    @if(!$commercialReport['service_cost_complete'])
        <div class="alert alert-warning mt-3">
            تكلفة الخدمات غير مكتملة لذلك لا يمكن عرض هامش نهائي
            <a href="{{ route('admin.operating-costs.index') }}">فواتير التشغيل</a>
            @foreach($commercialReport['cost_warnings'] as $warning)<div>• {{ $warning }}</div>@endforeach
        </div>
    @endif

    <div class="info-section mt-4">
        <h3 class="section-title"><i class="fa fa-tags ml-2"></i> الفئات خلال الفترة</h3>
        <p class="text-muted">المبيعات واستهلاك الاستفسارات حسب الفئة وقت العملية وليس الفئة التي انتقل إليها الطالب لاحقًا</p>
        @if(collect($commercialReport['plan_breakdown'])->isEmpty())
            <p class="text-muted">لا توجد عمليات في هذه الفترة</p>
        @else
            {{ $reportTables['plans'] }}
        @endif
    </div>

    <div class="info-section mt-4">
        <h3 class="section-title"><i class="fa fa-users ml-2"></i> كشف الطلاب</h3>
        @if($commercialReport['student_rows']->isEmpty())
            <p class="text-muted">لا يوجد طلاب في الكورس بعد</p>
        @else
            {{ $reportTables['students'] }}
        @endif
        @if($commercialReport['student_rows']->hasPages())
            <div class="mt-3 d-flex justify-content-center">
                {{ $commercialReport['student_rows']->onEachSide(1)->links() }}
            </div>
        @endif
    </div>
</div>
