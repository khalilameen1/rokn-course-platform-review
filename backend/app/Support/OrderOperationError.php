<?php

declare(strict_types=1);

namespace App\Support;

use App\Exceptions\SettlementRejected;

final class OrderOperationError
{
    public static function message(\Throwable $exception): string
    {
        if ($exception instanceof SettlementRejected) {
            return $exception->reason->message();
        }

        return match ($exception->getMessage()) {
            'A financially reversed order cannot be approved again.' => 'لا يمكن اعتماد طلب عُكس ماليًا',
            'Wallet course orders can only be created by the wallet purchase flow.' => 'طلبات الكورسات بعملات ركن تُنشأ من مسار الشراء فقط',
            'Provider-controlled orders require verified provider evidence.',
            'Provider-controlled orders cannot be changed manually.' => 'حالة هذا الطلب يحددها مزود الدفع بعد التحقق',
            'A settled order cannot be rejected. Register a refund or chargeback for finance review.',
            'A settled order cannot be cancelled. Register a refund or chargeback for finance review.' => "الطلب المسدد لا يُلغى من هنا\nسجّل الاسترداد أو الاعتراض للمراجعة المالية",
            'Only an already-pending order can remain pending.',
            'Only pending orders can remain pending.' => 'هذه العملية متاحة للطلبات المعلقة فقط',
            'Only a pending manual order can be approved by an administrator.' => 'لا يمكن اعتماد طلب مغلق من لوحة الإدارة',
            'Invalid financial review resolution.' => 'قرار المراجعة المالية غير صالح',
            'Financial resolution event key was reused for another decision.' => "تغير القرار أثناء الحفظ\nحدّث الصفحة ثم أعد المحاولة",
            'Only an issued payment under financial review can be resolved.' => 'هذا الطلب غير متاح للتسوية المالية',
            'Invalid course compensation.' => 'بيانات التعويض غير صالحة',
            'Only a settled wallet course order can be compensated.' => 'التعويض متاح لكورس مسدد بعملات ركن فقط',
            'This legacy order has no verifiable wallet debit.' => 'لا يوجد خصم موثق يمكن تعويضه لهذا الطلب',
            'Compensation exceeds the remaining order amount.' => 'قيمة التعويض أكبر من المبلغ المتبقي',
            'An order must reference exactly one course or coin package.',
            'An order must belong to a learner.',
            'Coin package order is incomplete and cannot be approved.',
            'Course order is incomplete and cannot be approved.' => 'بيانات الطلب غير مكتملة ولا يمكن اعتماده',
            default => self::unexpectedLifecycleError($exception),
        };
    }

    private static function unexpectedLifecycleError(\Throwable $exception): string
    {
        report($exception);

        return "تعذّر تنفيذ التغيير\nحدّث الصفحة ثم أعد المحاولة";
    }
}
