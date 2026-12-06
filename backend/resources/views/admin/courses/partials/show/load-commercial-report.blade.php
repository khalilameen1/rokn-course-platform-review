<a href="{{ route('admin.courses.show', [$course, 'tab' => 'commercial-report', 'period' => $reportPeriod->key]) }}#commercial-report"
   x-effect="if (tab === 'commercial-report') window.location.assign($el.href)">عرض تقرير الطلاب والدخل</a>
