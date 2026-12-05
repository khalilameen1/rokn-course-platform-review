<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Services\AdminPaymentOperationsReadService;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class OrderIndexRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:'.AdminPaymentOperationsReadService::SEARCH_LENGTH],
            'state' => ['nullable', Rule::in([
                'created', 'pending', 'paid', 'failed', 'expired', 'cancelled',
            ])],
            'payment_method' => ['nullable', 'string', 'max:64'],
            'package_id' => ['nullable', 'integer', 'exists:packages,id'],
            'user_search' => ['nullable', 'string', 'max:'.AdminPaymentOperationsReadService::PARTY_SEARCH_LENGTH],
            'course_search' => ['nullable', 'string', 'max:'.AdminPaymentOperationsReadService::PARTY_SEARCH_LENGTH],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', ...($this->filled('date_from') ? ['after_or_equal:date_from'] : [])],
            'amount_min' => ['nullable', 'numeric', 'min:0', 'max:'.AdminPaymentOperationsReadService::MAX_FILTER_AMOUNT],
            // gte against an absent amount_min rejects a lone "up to" filter.
            'amount_max' => array_values(array_filter([
                'nullable', 'numeric', 'min:0',
                $this->filled('amount_min') ? 'gte:amount_min' : null,
                'max:'.AdminPaymentOperationsReadService::MAX_FILTER_AMOUNT,
            ])),
        ];
    }
}
