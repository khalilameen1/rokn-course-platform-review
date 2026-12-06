<?php

declare(strict_types=1);

use App\Models\Course;
use App\Models\CourseAccessPlan;
use App\Models\CourseCheckout;
use App\Models\Order;
use App\Services\CourseCashOrder;
use App\Services\KashierConfigurationService;
use Lunar\Base\ValueObjects\Cart\TaxBreakdown;
use Lunar\Models\Channel;
use Lunar\Models\Order as LunarOrder;

final readonly class CourseOrderTrial
{
    public function __construct(private CourseCashOrder $fulfilment) {}

    public function issue(CourseCheckout $checkout): Order
    {
        app(KashierConfigurationService::class)->get();
        $terms = $checkout->terms;
        $plan = CourseAccessPlan::where('course_id', $checkout->course_id)->where('code', $terms['access_plan_code'])->firstOrFail();
        $total = $terms['final_price'];
        if ($total < 1 || $total !== $terms['original_price'] - $terms['discount_amount']) {
            throw new DomainException('Invalid course payment amount.');
        }

        $prices = [
            'sub_total' => $terms['original_price'],
            'discount_total' => $terms['discount_amount'],
            'tax_total' => 0,
            'tax_breakdown' => new TaxBreakdown,
            'total' => $total,
        ];
        $coins = $terms['allocation']['reward_coins'];
        $order = LunarOrder::create($prices + [
            'reference' => 'CRS-'.strtoupper(str_replace('-', '', $checkout->public_id)),
            'currency_code' => 'EGP',
            'channel_id' => Channel::where('handle', 'course')->sole()->id,
            'shipping_total' => 0,
            'user_id' => $checkout->user_id,
            'status' => Order::STATUS_PENDING,
            'course_id' => $checkout->course_id,
            'access_plan_id' => $plan->id,
            'access_plan_snapshot' => json_encode($terms['plan_contract'] + ['purchased_at' => now()->toIso8601String()], JSON_THROW_ON_ERROR),
            'parent_order_id' => $terms['enrollment_order_id'],
            'purpose' => $terms['mode'] === 'upgrade' ? Order::PURPOSE_COURSE_PLAN_UPGRADE : 'course_purchase',
            'checkout_request_key' => $checkout->public_id,
            'checkout_expires_at' => now()->addMinutes(Order::KASHIER_CHECKOUT_TTL_MINUTES),
            'payment_method' => Order::PAYMENT_METHOD_KASHIER,
            'reward_coins' => $coins, 'total_coins' => $coins, 'paid_coins' => 0,
            'financial_status' => Order::FINANCIAL_PENDING,
        ]);
        $order->lines()->create($prices + [
            'type' => 'digital',
            'identifier' => 'course-plan-'.$plan->id,
            'description' => Course::findOrFail($checkout->course_id)->name_ar,
            'option' => $plan->name_ar,
            'quantity' => 1,
            'unit_price' => $terms['original_price'],
        ]);

        return Order::findOrFail($order->id);
    }

    public function grant(Order $order): void
    {
        $this->fulfilment->grant($order);
        $native = LunarOrder::findOrFail($order->id);
        $native->transactions()->firstOrCreate([
            'type' => 'capture',
            'driver' => 'kashier',
            'reference' => $order->transaction_id,
        ], [
            'success' => true,
            'amount' => $native->getRawOriginal('total'),
            'status' => 'captured',
            'captured_at' => now(),
        ]);
    }
}
