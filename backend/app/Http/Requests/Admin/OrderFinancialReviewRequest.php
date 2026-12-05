<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\FinancialEntitlementHold;
use Illuminate\Foundation\Http\FormRequest;

final class OrderFinancialReviewRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'resolution' => ['required', \Illuminate\Validation\Rule::in(array_keys(FinancialEntitlementHold::RESOLUTIONS))],
            'note' => ['required', 'string', 'min:'.FinancialEntitlementHold::NOTE_MIN, 'max:'.FinancialEntitlementHold::NOTE_MAX],
        ];
    }
}
