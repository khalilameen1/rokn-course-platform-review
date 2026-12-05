<?php

namespace App\Http\Requests\Admin;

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
            'title_ar' => ['required', 'string', 'min:3', 'max:80', new KnownNotificationPlaceholders],
            'title_en' => ['nullable', 'string', 'min:3', 'max:80', new KnownNotificationPlaceholders],
            'description_ar' => [
                ($notification?->system_key ?? $this->input('system_key')) === 'guest_registration_prompt' ? 'nullable' : 'required',
                'string', 'min:3', 'max:240', new KnownNotificationPlaceholders,
            ],
            'description_en' => ['nullable', 'string', 'min:3', 'max:240', new KnownNotificationPlaceholders],
            'action_label_ar' => [Rule::requiredIf($this->isWelcomeOffer() && $this->boolean('is_active') && ($this->has('action_label_ar') || blank($notification?->action_label_ar))), 'nullable', 'string', 'max:80'],
            'action_label_en' => 'nullable|string|max:80',
            'secondary_action_label_ar' => [Rule::requiredIf($this->isWelcomeOffer() && $this->boolean('is_active') && ($this->has('secondary_action_label_ar') || blank($notification?->secondary_action_label_ar))), 'nullable', 'string', 'max:80'],
            'secondary_action_label_en' => 'nullable|string|max:80',
            'link' => [
                'nullable',
                'string',
                'max:2000',
                new RoknNotificationDestination,
            ],
            'is_active' => 'nullable|boolean',
            'is_dismissible' => 'nullable|boolean',
            'priority' => 'required|integer|min:0|max:1000',
            'cooldown_hours' => 'required|integer|min:0|max:8760',
            'starts_at' => 'nullable|date',
            'ends_at' => ['nullable', 'date', ...($this->filled('starts_at') ? ['after:starts_at'] : [])],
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

            if (! $this->boolean('is_active')) {
                return;
            }

            // The app owns the login action; it must not need a deep link or
            // pass through the generic content destination pairing validator.
            if ($this->isWelcomeOffer()) {
                return;
            }

            $stored = $this->route('admin_notification');
            $hasLink = RoknAppLink::normalize($this->input('link', $stored?->link)) !== null;
            $hasArabicAction = trim((string) $this->input('action_label_ar', $stored?->action_label_ar)) !== '';
            if ($hasLink && ! $hasArabicAction) {
                $validator->errors()->add('action_label_ar', 'اكتب نص الزر الذي سيفتح الوجهة');
            } elseif (! $hasLink && $hasArabicAction) {
                $validator->errors()->add('link', 'اختر وجهة للزر أو احذف نصه');
            }
        });
    }
}
