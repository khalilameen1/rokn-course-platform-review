<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\FeedbackReport;
use App\Rules\SupportAssignee;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class SupportCaseStateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'version' => 'required|integer|min:1',
            'status' => ['required', Rule::in(array_keys(FeedbackReport::STATUSES))],
            'priority' => ['required', Rule::in(array_keys(FeedbackReport::PRIORITIES))],
            'assigned_to' => ['nullable', 'integer', new SupportAssignee],
            'resolution_kind' => ['nullable', Rule::in(array_keys(FeedbackReport::RESOLUTIONS))],
        ];
    }
}
