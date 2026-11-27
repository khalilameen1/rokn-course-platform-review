<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

final class LegalCommercePolicyTest extends TestCase
{
    public function test_privacy_policies_describe_when_trainer_requests_are_sent(): void
    {
        $arabic = require resource_path('lang/ar/privacy.php');
        $english = require resource_path('lang/en/privacy.php');
        $arabicText = json_encode($arabic, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $englishText = json_encode($english, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        self::assertSame('2026-11-27', $arabic['version']);
        self::assertSame($arabic['version'], $english['version']);
        self::assertStringContainsString('نرسل سؤالك عند الضغط على إرسال', $arabicText);
        self::assertStringContainsString('فتح الشات أو قراءة تقرير محفوظ لا يرسل طلبًا جديدًا', $arabicText);
        self::assertStringContainsString('إلى خدمة بحث خارجية', $arabicText);
        self::assertStringContainsString('Your question is sent when you press Send', $englishText);
        self::assertStringContainsString('reading a saved report does not start a new request', $englishText);
        self::assertStringContainsString('may be sent to an external search service', $englishText);
    }

    public function test_arabic_terms_and_refund_policy_define_closed_loop_final_coin_purchases(): void
    {
        $terms = json_encode(
            require resource_path('lang/ar/terms.php'),
            JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
        );
        $returns = json_encode(
            require resource_path('lang/ar/returns.php'),
            JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
        );

        self::assertStringContainsString('شراء العملات نهائي بعد تأكيد الدفع', $terms);
        self::assertStringContainsString('لا يمكن بيعها أو تحويلها بين الحسابات أو استبدالها نقدًا', $returns);
        self::assertStringContainsString('حقوقك القانونية وسياسة المتجر', $terms);
        self::assertStringContainsString('وسيلة الدفع الأصلية فقط', $returns);
    }

    public function test_english_policy_keeps_mandatory_rights_and_provider_reversals_operational(): void
    {
        $terms = json_encode(
            require resource_path('lang/en/terms.php'),
            JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
        );
        $returns = json_encode(
            require resource_path('lang/en/returns.php'),
            JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
        );

        self::assertStringContainsString('A coin purchase is final once payment is confirmed', $terms);
        self::assertStringContainsString('Mandatory consumer rights remain', $terms);
        self::assertStringContainsString('coins or access tied to a refunded transaction are adjusted', $returns);
    }
}
