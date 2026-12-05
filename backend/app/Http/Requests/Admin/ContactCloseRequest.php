<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\Contact;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class ContactCloseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'editor_version' => ['required', 'string', 'size:64'],
            'outcome' => ['required', Rule::in(array_keys(Contact::CLOSURE_OUTCOMES))],
            'resolution_note' => ['nullable', 'string', 'max:'.Contact::NOTE_MAX_LENGTH],
            'confirm_close' => ['accepted'],
        ];
    }

    public function messages(): array
    {
        return ['outcome.required' => 'اختر نتيجة المعالجة.', 'outcome.in' => 'نتيجة المعالجة غير صالحة.', 'confirm_close.accepted' => 'أكد أنك راجعت الطلب قبل إغلاقه.'];
    }
}
