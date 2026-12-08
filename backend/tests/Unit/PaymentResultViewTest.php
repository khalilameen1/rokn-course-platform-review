<?php

declare(strict_types=1);

namespace Tests\Unit;

use Tests\TestCase;

final class PaymentResultViewTest extends TestCase
{
    public function test_course_receipt_shows_the_subscription_and_transaction(): void
    {
        $receipt = $this->view('payment.result', [
            'success' => true,
            'course_payment' => true,
            'coins_credited' => 0,
            'transaction_id' => 'TX-COURSE-21',
        ]);

        $receipt->assertSee('<h1>تمت عملية الدفع بنجاح!</h1>', false)
            ->assertSeeText('تم تفعيل اشتراك الكورس')
            ->assertSee('<span class="detail-value">TX-COURSE-21</span>', false)
            ->assertDontSeeText('محفظتك')
            ->assertDontSee('<div class="coins-badge">', false);
    }

    public function test_wallet_receipt_shows_only_the_coins_credited_on_this_return(): void
    {
        $this->view('payment.result', ['success' => true, 'coins_credited' => 120])
            ->assertSeeText('أُضيفت العملات إلى محفظتك')
            ->assertSeeText('120 عملة')
            ->assertDontSeeText('اشتراك الكورس');

        $this->view('payment.result', ['success' => true, 'message' => 'تمت معالجة الدفع من قبل'])
            ->assertSeeText('تمت معالجة الدفع من قبل')
            ->assertDontSeeText('أُضيفت العملات')
            ->assertDontSeeText('رقم المعاملة');
    }

    public function test_failed_payment_displays_the_failure_reason(): void
    {
        $this->view('payment.result', ['success' => false, 'message' => 'لم تكتمل عملية الدفع'])
            ->assertSee('<h1>فشلت عملية الدفع</h1>', false)
            ->assertSeeText('لم تكتمل عملية الدفع')
            ->assertDontSeeText('تم تفعيل اشتراك الكورس');
    }

    public function test_pending_payment_is_not_rendered_as_a_failure(): void
    {
        $html = view('payment.result', [
            'success' => false,
            'pending' => true,
            'order_ref' => 'PKG-PENDING-VIEW',
            'message' => 'جار التحقق من العملية',
        ])->render();

        self::assertStringContainsString('جار تأكيد الدفع', $html);
        self::assertStringContainsString('var PAYMENT_STATUS  = "pending"', $html);
        self::assertStringNotContainsString('<h1>فشلت عملية الدفع</h1>', $html);
        self::assertStringContainsString('window.location.replace(deepLinkUrl)', $html);
    }
}
