<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Support\NotificationAudience;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class NotificationAudienceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'audience' => ['required', 'string', Rule::in(array_keys(NotificationAudience::LABELS))],
            'course_id' => ['nullable', 'required_unless:audience,all', 'integer', 'exists:courses,id'],
            'notification_kind' => ['nullable', 'string', 'in:marketing,service'],
        ];
    }
}
