<?php

declare(strict_types=1);

namespace App\Services;

use App\Commerce\CourseOrder;
use App\Models\CourseAccessPlan;
use App\Models\CourseCheckout;
use App\Models\Order;
use App\Models\User;
use App\Support\Money;
use Lunar\Base\ValueObjects\Cart\TaxBreakdown;
use Lunar\Models\Channel;

final readonly class CourseCashOrder
{
    public function __construct(private CourseEnrollmentWriter $enrollments, private WalletService $wallet) {}

    public function issue(CourseCheckout $checkout): Order
    {
        app(KashierConfigurationService::class)->get();
        $terms = $checkout->terms;
        $plan = CourseAccessPlan::where('course_id', $checkout->course_id)->where('code', $terms['access_plan_code'])->firstOrFail();
        $amount = static fn (int $minor): string => Money::ofEgp($minor)->div(100)->toDecimalString();

        if ($terms['final_price'] < 1 || $terms['final_price'] !== $terms['original_price'] - $terms['discount_amount']) {
            throw new \DomainException('Invalid course payment amount.');
        }
        $snapshot = $terms['plan_contract'] + ['purchased_at' => now()->toIso8601String()];
        $order = new Order([
            'user_id' => $checkout->user_id, 'course_id' => $checkout->course_id,
            'access_plan_id' => $plan->id, 'access_plan_snapshot' => $snapshot,
            'parent_order_id' => $terms['enrollment_order_id'],
            'purpose' => $terms['mode'] === 'upgrade' ? Order::PURPOSE_COURSE_PLAN_UPGRADE : 'course_purchase',
            'order_ref' => 'CRS-'.strtoupper(str_replace('-', '', $checkout->public_id)),
            'checkout_request_key' => $checkout->public_id,
            'checkout_expires_at' => now()->addMinutes(Order::KASHIER_CHECKOUT_TTL_MINUTES),
            'payment_method' => Order::PAYMENT_METHOD_KASHIER,
            'amount' => $amount($terms['original_price']), 'discount_amount' => $amount($terms['discount_amount']),
            'final_amount' => $amount($terms['final_price']),
            'reward_coins' => $terms['allocation']['reward_coins'],
            'total_coins' => $terms['allocation']['reward_coins'], 'paid_coins' => 0,
            'status' => Order::STATUS_PENDING, 'financial_status' => Order::FINANCIAL_PENDING,
        ]);
        $order->channel_id = Channel::where('handle', 'course')->sole()->id;
        $order->save();
        $native = CourseOrder::forPayment($order);
        activity()->performedOn($native)->event('created')
            ->withProperties(['attributes' => ['status' => $order->status]])->log('created');
        $native->lines()->create([
            'type' => 'digital', 'identifier' => 'course-plan-'.$plan->id,
            'description' => $plan->course()->firstOrFail()->name_ar, 'option' => $plan->name_ar,
            'unit_price' => $terms['original_price'], 'quantity' => 1,
            'sub_total' => $terms['original_price'], 'discount_total' => $terms['discount_amount'],
            'tax_total' => 0, 'tax_breakdown' => new TaxBreakdown, 'total' => $terms['final_price'],
        ]);

        return $order;
    }

    /** The provider capture holds the learner and order locks through the receipt, debit and grant. */
    public function grant(Order $order): void
    {
        $checkout = CourseCheckout::where('course_order_id', $order->id)->where('user_id', $order->user_id)
            ->where('course_id', $order->course_id)->lockForUpdate()->firstOrFail();
        if ($checkout->status === 'completed') {
            return;
        }
        $terms = $checkout->terms;
        $coins = (int) $order->reward_coins;
        $existing = $this->enrollments->lockedFor((int) $order->user_id, (int) $order->course_id);
        $plan = CourseAccessPlan::where('course_id', $order->course_id)->findOrFail($order->access_plan_id);
        $user = User::findOrFail($order->user_id);
        if (!$user->active || $terms['funding_mode'] !== 'course_payment'
            || $plan->code !== $terms['access_plan_code'] || $terms['final_price'] < 1
            || Money::ofEgp($order->final_amount)->toCents() !== $terms['final_price']
            || $coins !== $terms['allocation']['reward_coins']
            || ($order->isCoursePlanUpgrade()
                ? !$existing?->isActive() || $existing->id !== $terms['enrollment_id'] || $existing->access_plan_order_id !== $terms['enrollment_order_id']
                : $existing?->isActive())) {
            throw new \DomainException('Captured course payment requires reconciliation.');
        }
        if ($coins) {
            if ($this->wallet->balances($user)['reward'] < $coins) {
                throw new \DomainException('Reserved course rewards are unavailable.');
            }
            $debit = $this->wallet->debit($user->id, $coins, 'course_purchase', 'course-redemption:'.$order->id, $order->course()->firstOrFail(), [], $coins);
            if ((int) $debit->reward_amount !== $coins) {
                throw new \DomainException('Course redemption must use earned coins.');
            }
            $order->update(['wallet_transaction_id' => $debit->id]);
        }
        $snapshot = $order->access_plan_snapshot;
        if ($order->isCoursePlanUpgrade()) {
            $this->enrollments->applyPlanUpgrade($existing, $order, $plan, $snapshot);
        } else {
            $this->enrollments->grantPurchasedPlan($existing, $user->id, $plan->course_id, $order, $plan, $snapshot);
        }
        $checkout->update(['status' => 'completed', 'completed_at' => now(), 'error_code' => null]);
        app(ProductEventService::class)->recordCourseCheckoutTransition($user, $checkout, 'purchase_completed');
    }
}
