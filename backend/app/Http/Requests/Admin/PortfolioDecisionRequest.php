<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

final class PortfolioDecisionRequest extends FormRequest
{
    public const REJECTION_REASON_MAX_LENGTH = 2000;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'revision' => ['required', 'integer', 'min:1'],
            'snapshot_hash' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/'],
            'decision' => ['required', 'in:approved,rejected'],
            'reason' => ['nullable', 'required_if:decision,rejected', 'string', 'max:'.self::REJECTION_REASON_MAX_LENGTH],
        ];
    }
}
