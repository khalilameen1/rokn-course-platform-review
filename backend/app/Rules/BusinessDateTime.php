<?php

declare(strict_types=1);

namespace App\Rules;

use App\Support\BusinessClock;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use InvalidArgumentException;

final class BusinessDateTime implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value)) {
            try {
                if (BusinessClock::localInputToUtc($value) !== null) {
                    return;
                }
            } catch (InvalidArgumentException) {
            }
        }

        $fail('أدخل التاريخ والوقت بتوقيت القاهرة');
    }
}
