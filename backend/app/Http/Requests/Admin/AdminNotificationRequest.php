<?php

namespace App\Http\Requests\Admin;

use App\Rules\BusinessDateTime;
use App\Support\NotificationTemplateCopy;
use App\Models\AdminNotification;
use App\Rules\KnownNotificationPlaceholders;
use App\Rules\RoknNotificationDestination;
use App\Support\RoknAppLink;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class AdminNotificationRequest extends FormRequest
{
    private function isWelcomeOffer(): bool
    {
        $notification = $this->route('admin_notification');

        return ($notification?->system_key ?? $this->input('system_key')) === 'guest_registration_prompt';
    }

    protected function prepareForValidation(): void
    {
        if ($this->isWelcomeOffer()) {
            // Accept older editor payloads without making ignored recurring
            // campaign controls authoritative for this one-time login journey.
            $this->merge(AdminNotification::presentationOverrides('guest_registration_prompt'));
        }
    }

    /** @return bool */
    public function authorize()
    {
        return true;
    }

    /** @return array */
    public function rules()
    {
        $notification = $this->route('admin_notification');
        if (! $notification && $this->isMethod('post')) {
            $notification = AdminNotification::query()
                ->where('authoring_request_id', (string) $this->input('authoring_request_id'))
                ->first();
        }

        return [
            'system_key' => [
                'nullable',
                'string',
                'max:80',
                'regex:/^[a-z0-9_]+$/',
                Rule::in(AdminNotification::SYSTEM_KEYS),
                Rule::unique('admin_notifications', 'system_key')->ignore($notification?->id),
            ],
            'surface' => ['required', Rule::in(array_keys(AdminNotification::SURFACES))],
            'title_ar' => ['required', 'string', 'min:'.NotificationTemplateCopy::MIN_LENGTH, 'max:'.NotificationTemplateCopy::TITLE_MAX, new KnownNotificationPlaceholders],
            'title_en' => ['nullable', 'string', 'min:'.NotificationTemplateCopy::MIN_LENGTH, 'max:'.NotificationTemplateCopy::TITLE_MAX, new KnownNotificationPlaceholders],
            'description_ar' => [
                ($notification?->system_key ?? $this->input('system_key')) === 'guest_registration_prompt' ? 'nullable' : 'required',
                'string', 'min:'.NotificationTemplateCopy::MIN_LENGTH, 'max:'.NotificationTemplateCopy::BODY_MAX, new KnownNotificationPlaceholders,
            ],
            'description_en' => ['nullable', 'string', 'min:'.NotificationTemplateCopy::MIN_LENGTH, 'max:'.NotificationTemplateCopy::BODY_MAX, new KnownNotificationPlaceholders],
            'action_label_ar' => ['nullable', 'string', 'max:'.NotificationTemplateCopy::ACTION_MAX],
            'action_label_en' => 'nullable|string|max:'.NotificationTemplateCopy::ACTION_MAX,
            'secondary_action_label_ar' => ['nullable', 'string', 'max:'.NotificationTemplateCopy::ACTION_MAX],
            'secondary_action_label_en' => 'nullable|string|max:'.NotificationTemplateCopy::ACTION_MAX,
            'link' => [
                'nullable',
                'string',
                'max:'.NotificationTemplateCopy::LINK_MAX,
                new RoknNotificationDestination,
            ],
            'is_active' => 'nullable|boolean',
            'is_dismissible' => 'nullable|boolean',
            'priority' => 'required|integer|min:0|max:'.AdminNotification::MAX_PRIORITY,
            'cooldown_hours' => 'required|integer|min:0|max:'.AdminNotification::MAX_COOLDOWN_HOURS,
            'starts_at' => ['nullable', new BusinessDateTime],
            'ends_at' => ['nullable', new BusinessDateTime, ...($this->filled('starts_at') ? ['after:starts_at'] : [])],
            'image' => 'nullable|image|max:4096',
            'remove_image' => 'nullable|boolean',
            'authoring_request_id' => [$this->isMethod('post') ? 'required' : 'nullable', 'uuid'],
            'editor_version' => [$this->isMethod('put') || $this->isMethod('patch') ? 'required' : 'nullable', 'string', 'size:64'],
        ];
    }

    /**
     * @return array
     */
    public function attributes()
    {
        return [
            'title_ar' => 'عنوان الإشعار',
            'title_en' => 'عنوان الإشعار بالإنجليزية',
            'description_ar' => 'نص الإشعار',
            'description_en' => 'نص الإشعار بالإنجليزية',
            'link' => 'وجهة زر الإشعار',
            'image' => 'صورة الإشعار',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $systemKey = trim((string) ($this->route('admin_notification')?->system_key ?? $this->input('system_key')));
            $surface = trim((string) $this->input('surface'));
            if ($systemKey === '' && $surface !== 'announcement') {
                $validator->errors()->add(
                    'surface',
                    'الإعلان اليدوي يظهر في مساحة الإعلانات فقط'
                );
            }

            $stored = $this->route('admin_notification');
            $fields = $this->only(['link', 'action_label_ar', 'secondary_action_label_ar'])
                + ($stored?->only(['link', 'action_label_ar', 'secondary_action_label_ar']) ?? []);
            $fields['link'] = RoknAppLink::normalize($fields['link'] ?? null);
            $required = NotificationTemplateCopy::requiredActions(
                $this->boolean('is_active', (bool) $stored?->is_active), $this->isWelcomeOffer(),
                $fields['link'], $fields['action_label_ar'] ?? null
            );
            foreach ($required as $field => $message) {
                if (blank($fields[$field] ?? null)) {
                    $validator->errors()->add($field, $message);
                }
            }
        });
    }
}
