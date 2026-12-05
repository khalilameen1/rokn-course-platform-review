<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\Package;
use App\Support\StoreProductId;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class PackageProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        foreach (['is_active', 'direct_enabled', 'google_enabled', 'apple_enabled'] as $field) {
            if ($this->isMethod('post') || $this->has($field)) {
                $this->merge([$field => $this->boolean($field)]);
            }
        }
    }

    public function rules(): array
    {
        $package = $this->route('package');

        $productIds = [];
        foreach (StoreProductId::cases() as $store) {
            $enabled = $this->boolean($store->enabledField(), (bool) $package?->getAttribute($store->enabledField()));
            $needsProductId = $enabled && ($this->has($store->field()) || blank($package?->getAttribute($store->field())));
            $productIds[$store->field()] = [
                Rule::requiredIf($needsProductId), 'nullable', 'string',
                'max:'.StoreProductId::MAX_LENGTH, 'regex:'.$store->pattern(),
                Rule::unique('packages', $store->field())->ignore($package?->id),
            ];
        }

        return [
            ...$productIds,
            'name_ar' => 'required|string|max:255',
            'name_en' => 'required|string|max:255',
            'price' => Package::PRICE_RULES,
            'coins' => 'required|integer|min:1',
            'sort_order' => 'nullable|integer|min:0|max:'.Package::MAX_SORT_ORDER,
            'is_active' => 'sometimes|required|boolean',
            'direct_enabled' => 'sometimes|required|boolean',
            'google_enabled' => 'sometimes|required|boolean',
            'apple_enabled' => 'sometimes|required|boolean',
            'authoring_request_id' => [$package ? 'nullable' : 'required', 'uuid'],
        ] + ['editor_version' => [$package ? 'required' : 'nullable', 'string', 'size:64']];
    }

    public function authoringData(): array
    {
        $data = $this->validated();
        unset($data['authoring_request_id'], $data['editor_version']);
        if (array_key_exists('sort_order', $data)) {
            $data['sort_order'] = (int) ($data['sort_order'] ?? Package::DEFAULT_SORT_ORDER);
        }

        return $data;
    }
}
