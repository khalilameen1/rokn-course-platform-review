<?php

declare(strict_types=1);

namespace App\Rules;

use App\Support\NotificationTemplateVariables;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

final class KnownNotificationPlaceholders implements ValidationRule
{
    public function __construct(private readonly ?string $systemKey = null) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (NotificationTemplateVariables::missing((string) $value, NotificationTemplateVariables::namesFor($this->systemKey)) !== []) {
            $fail('يوجد متغير غير متاح لهذا القالب');
        }
    }
}
