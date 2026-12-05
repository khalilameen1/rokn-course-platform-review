<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Rules\BusinessDateTime;
use App\Services\AdminProductFeatureAuthoringService;
use Illuminate\Foundation\Http\FormRequest;

final class ProductFeatureUpdateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'enabled' => ['required', 'boolean'],
            'rollout_percentage' => ['required', 'integer', 'min:0', 'max:100'],
            'reason' => ['required', 'string', 'min:'.AdminProductFeatureAuthoringService::MIN_REASON_LENGTH, 'max:'.AdminProductFeatureAuthoringService::MAX_REASON_LENGTH],
            'expires_at' => ['nullable', new BusinessDateTime],
            'editor_version' => ['required', 'string', 'size:64'],
        ];
    }
}
