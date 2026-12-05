<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Services\AdminPublicContentAuthoringService;
use App\Support\ManagedContentPage;
use Illuminate\Foundation\Http\FormRequest;

final class PublicContentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            ...array_fill_keys(ManagedContentPage::fields(), 'nullable|string|max:'.AdminPublicContentAuthoringService::MAX_TEXT_LENGTH),
            'editor_version' => 'required|string|size:64',
        ];
    }
}
