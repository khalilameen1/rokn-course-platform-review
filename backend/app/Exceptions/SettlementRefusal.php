<?php

declare(strict_types=1);

namespace App\Exceptions;

enum SettlementRefusal: string
{
    case FutureDate = 'Settlement time cannot be in the future.';
    case NetMismatch = 'Settlement net does not equal gross minus fees.';
    case GrossMismatch = 'Settlement gross does not match the captured gross.';
    case CurrencyMismatch = 'Settlement currency does not match the captured currency.';
    case IneligibleOrder = 'Only an approved paid package can be settled.';
    case TestPurchase = 'Test purchases cannot be settled as live revenue.';
    case AlreadySettled = 'Settlement was already recorded.';

    public function message(): string
    {
        return match ($this) {
            self::FutureDate => 'وقت التسوية لا يمكن أن يكون في المستقبل',
            self::NetMismatch => 'يجب أن يساوي الصافي الإجمالي ناقص رسوم المزود',
            self::GrossMismatch => 'إجمالي كشف التسوية لا يطابق إجمالي العملية المسجل',
            self::CurrencyMismatch => 'عملة كشف التسوية لا تطابق عملة العملية',
            self::IneligibleOrder => 'التسوية متاحة فقط لطلب شحن مدفوع ومعتمد',
            self::TestPurchase => 'عمليات الاختبار لا تتحول إلى إيراد حقيقي',
            self::AlreadySettled => 'تم توثيق صافي العملية بالفعل',
        };
    }
}
