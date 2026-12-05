<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\PaymentReconciliationFinding;
use Illuminate\Foundation\Http\FormRequest;

final class PaymentFindingTransitionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'note' => ['required', 'string', 'min:'.PaymentReconciliationFinding::MIN_NOTE_LENGTH, 'max:'.PaymentReconciliationFinding::MAX_NOTE_LENGTH],
            'editor_version' => ['required', 'string', 'size:64'],
        ];
    }
}
