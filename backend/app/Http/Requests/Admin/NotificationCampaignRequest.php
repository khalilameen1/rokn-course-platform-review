<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Support\EditorialImageUpload;

use App\Models\NotificationCampaign;
use App\Rules\RoknNotificationDestination;
use App\Support\NotificationAudience;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class NotificationCampaignRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $rules = [
            'title_ar' => ['required', 'string', 'max:'.NotificationCampaign::TITLE_MAX_LENGTH],
            'message_ar' => ['required', 'string', 'max:'.NotificationCampaign::MESSAGE_MAX_LENGTH],
            'title_en' => ['nullable', 'string', 'max:'.NotificationCampaign::TITLE_MAX_LENGTH],
            'message_en' => ['nullable', 'string', 'max:'.NotificationCampaign::MESSAGE_MAX_LENGTH],
            'course_id' => ['nullable', 'required_unless:audience,all', 'integer', 'exists:courses,id'],
            'audience' => ['required', 'string', Rule::in(array_keys(NotificationAudience::LABELS))],
            'notification_kind' => ['nullable', 'string', 'in:marketing,service'],
            'image' => EditorialImageUpload::requestRules(),
            'action_label' => ['nullable', 'string', 'max:'.NotificationCampaign::ACTION_LABEL_MAX_LENGTH],
            'action_link' => [
                'nullable',
                'string',
                'max:'.RoknNotificationDestination::MAX_LENGTH,
                new RoknNotificationDestination,
            ],
            'send_at' => ['nullable', 'date_format:Y-m-d\\TH:i'],
        ];

        return $rules + ($this->routeIs('admin.notifications.test')
            ? ['test_email' => ['required', 'email:rfc', 'max:255']]
            : [
                'user_id' => ['nullable', 'integer', 'exists:users,id'],
                'authoring_request_id' => ['required', 'uuid'],
                // Pre-send recipient confirmation remains mandatory for broadcasts.
                'confirm_send' => ['exclude_with:user_id', 'accepted'],
            ]);
    }

    public function messages(): array
    {
        return [
            'confirm_send.accepted' => 'راجع عدد المستلمين وأكّد الإرسال',
            'test_email.required' => 'اكتب بريد حساب الطالب الذي سيستلم التجربة',
        ];
    }
}
