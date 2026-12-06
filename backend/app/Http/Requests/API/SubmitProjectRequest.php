<?php

declare(strict_types=1);

namespace App\Http\Requests\API;

use App\Models\ProjectSubmission;
use App\Support\ProjectSubmissionText;
use App\Services\ProjectSubmissionFilePolicy;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class SubmitProjectRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (! $this->filled('client_submission_id') && $this->hasHeader('Idempotency-Key')) {
            $this->merge(['client_submission_id' => $this->header('Idempotency-Key')]);
        }
    }

    public function rules(ProjectSubmissionFilePolicy $files): array
    {
        $file = [
            'file',
            'min:1',
            'max:'.ProjectSubmissionFilePolicy::maximumFileKilobytes(),
            'mimetypes:'.implode(',', $files->requestMimeTypes()),
        ];

        return [
            'submission_text' => 'nullable|string|max:'.ProjectSubmissionText::maximumCodePoints(),
            'submission_file' => ['nullable', ...$file],
            'submission_files' => 'nullable|array|max:'.ProjectSubmissionFilePolicy::MAX_FILES,
            'submission_files.*' => $file,
            'submission_attachment_ids' => 'sometimes|required|array|list|min:1|max:'.ProjectSubmissionFilePolicy::MAX_FILES.'|prohibits:submission_file,submission_files',
            'submission_attachment_ids.*' => 'required|uuid|distinct',
            'client_submission_id' => [
                'nullable', 'string', 'max:'.ProjectSubmission::CLIENT_SUBMISSION_ID_MAX_LENGTH,
                ...($this->hasHeader('Idempotency-Key') ? [Rule::in([$this->header('Idempotency-Key')])] : []),
            ],
            'metadata' => 'nullable|array',
        ];
    }

    public function messages(): array
    {
        $message = 'اختر ملفًا بحجم '
            .ProjectSubmissionFilePolicy::maximumFileMegabytesLabel()
            .' ميجابايت أو أقل';
        $unsupportedFormat = 'صيغة الملف غير متاحة للتسليم';

        return [
            'submission_text.max' => "النص في تسليمك طويل\nاختصره وأعد الإرسال",
            'submission_file.max' => $message,
            'submission_files.*.max' => $message,
            'submission_file.mimetypes' => $unsupportedFormat,
            'submission_files.*.mimetypes' => $unsupportedFormat,
        ];
    }
}
