<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Services\PlatformCommercialReportService;

use App\Support\EnrollmentSource;
use App\Support\ReportPeriod;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class OperatingCostReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'period' => ['nullable', Rule::in(array_keys(ReportPeriod::labels()))],
            'course_id' => ['nullable', 'integer', 'exists:courses,id'],
            'plan' => ['nullable', 'string', 'max:'.PlatformCommercialReportService::PLAN_FILTER_LENGTH],
            'source' => ['nullable', Rule::enum(EnrollmentSource::class)],
            'q' => ['nullable', 'string', 'max:'.PlatformCommercialReportService::SEARCH_LENGTH],
            'per_page' => ['nullable', Rule::in([20, 30, 50, 100])],
        ];
    }
}
