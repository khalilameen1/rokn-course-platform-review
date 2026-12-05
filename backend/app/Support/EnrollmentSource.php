<?php

declare(strict_types=1);

namespace App\Support;

use Filament\Support\Contracts\HasLabel;

enum EnrollmentSource: string implements HasLabel
{
    case Purchase = 'purchase';
    case Grant = 'grant';
    case CourseCode = 'course_code';
    case GrantWithPurchase = 'grant_plus_purchase';
    case CodeWithPurchase = 'code_plus_purchase';

    public function getLabel(): string
    {
        return match ($this) {
            self::Purchase => 'شراء',
            self::Grant => 'منحة',
            self::CourseCode => 'كود كورس',
            self::GrantWithPurchase => 'منحة مع شراء',
            self::CodeWithPurchase => 'كود مع شراء',
        };
    }

    public function reportLabel(): string
    {
        return match ($this) {
            self::GrantWithPurchase => 'منحة + شراء/ترقية',
            self::CodeWithPurchase => 'كود إتاحة + شراء/ترقية',
            self::CourseCode => 'كود إتاحة',
            default => $this->getLabel(),
        };
    }
}
