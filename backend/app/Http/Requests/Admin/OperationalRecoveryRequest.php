<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Services\AdminOperationalRecoveryService;
use Illuminate\Foundation\Http\FormRequest;

final class OperationalRecoveryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'min:'.AdminOperationalRecoveryService::MIN_REASON_LENGTH, 'max:'.AdminOperationalRecoveryService::MAX_REASON_LENGTH],
        ];
    }
}
