<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Services\AdminSupportCaseReadService;
use App\Models\FeedbackReport;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class SupportCaseIndexRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'q' => 'nullable|string|max:'.AdminSupportCaseReadService::SEARCH_LENGTH,
            'status' => ['nullable', Rule::in(array_keys(FeedbackReport::STATUSES))],
            'category' => ['nullable', Rule::in(array_keys(FeedbackReport::CATEGORIES))],
            'priority' => ['nullable', Rule::in(array_keys(FeedbackReport::PRIORITIES))],
            'assigned_to' => 'nullable|integer|exists:users,id',
            'overdue' => 'nullable|boolean',
            'app_version' => 'nullable|string|max:'.AdminSupportCaseReadService::APP_VERSION_LENGTH,
            'course_id' => 'nullable|integer',
            'from' => 'nullable|date_format:Y-m-d',
            'to' => ['nullable', 'date_format:Y-m-d', ...($this->filled('from') ? ['after_or_equal:from'] : [])],
        ];
    }
}
