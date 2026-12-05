<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\Level;
use Illuminate\Foundation\Http\FormRequest;

final class LevelProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name_ar' => 'required|string|max:255', 'name_en' => 'required|string|max:255',
            'description_ar' => 'nullable|string|max:'.Level::DESCRIPTION_MAX_LENGTH, 'description_en' => 'nullable|string|max:'.Level::DESCRIPTION_MAX_LENGTH,
            'badge_image' => ['nullable', 'image', 'mimes:'.implode(',', Level::BADGE_FORMATS), 'max:'.Level::BADGE_MAX_KILOBYTES],
            'order' => 'nullable|integer|min:1|max:'.Level::MAX_ORDER,
            ...($this->isMethod('POST') ? ['authoring_request_id' => 'required|uuid'] : ['editor_version' => 'required|string|size:64']),
        ];
    }
}
