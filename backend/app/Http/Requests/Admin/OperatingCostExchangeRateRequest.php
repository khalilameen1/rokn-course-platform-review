<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\OperatingCostPool;
use Illuminate\Foundation\Http\FormRequest;

final class OperatingCostExchangeRateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'openrouter_usd_to_egp_rate' => ['required', 'numeric', 'min:'.OperatingCostPool::MIN_EXCHANGE_RATE, 'max:'.OperatingCostPool::MAX_EXCHANGE_RATE],
            'editor_version' => ['required', 'string', 'size:64'],
        ];
    }
}
