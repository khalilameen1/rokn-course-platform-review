<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Rules\BusinessDateTime;
use Illuminate\Foundation\Http\FormRequest;

final class OrderSettlementRequest extends FormRequest
{
    public const MAX_AMOUNT = 9999999999.99;
    public const MIN_GROSS = 0.01;
    public const MIN_REFERENCE_LENGTH = 3;
    public const MAX_REFERENCE_LENGTH = 191;
    public const CURRENCY_PATTERN = '/^[A-Za-z]{3}$/';

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'gross_amount' => ['required', 'numeric', 'min:'.self::MIN_GROSS, 'max:'.self::MAX_AMOUNT],
            'fee_amount' => ['required', 'numeric', 'min:0', 'max:'.self::MAX_AMOUNT],
            'net_amount' => ['required', 'numeric', 'min:0', 'max:'.self::MAX_AMOUNT],
            'currency' => ['required', 'string', 'size:3', 'regex:'.self::CURRENCY_PATTERN],
            'settled_at' => ['required', new BusinessDateTime],
            'provider_reference' => ['required', 'string', 'min:'.self::MIN_REFERENCE_LENGTH, 'max:'.self::MAX_REFERENCE_LENGTH],
        ];
    }
}
