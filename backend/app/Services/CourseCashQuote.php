<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\CourseCheckoutRejected;
use App\Models\Course;
use App\Models\CourseAccessPlan;
use App\Models\CourseEnrollment;
use App\Models\Order;
use App\Models\Setting;
use App\Models\User;
use App\Support\Money;

final readonly class CourseCashQuote
{
    public function __construct(private WalletService $wallet, private CourseAccessPlanService $plans) {}

    public function terms(User $user, Course $course, CourseAccessPlan $plan, ?CourseEnrollment $enrollment, array $input): array
    {
        if (isset($input['coupon_code']) && trim((string) $input['coupon_code']) !== '') {
            throw new CourseCheckoutRejected(CourseCheckoutRejected::COUPON_NOT_APPLICABLE);
        }

        $price = self::priceInPiastres($plan, $enrollment);
        if ($price === null) {
            throw new CourseCheckoutRejected(CourseCheckoutRejected::COURSE_NOT_AVAILABLE);
        }

        $settings = Setting::query()->first(['reward_discount_percent', 'reward_coin_piastres']);
        $percent = (int) $settings?->reward_discount_percent;
        $rate = (int) $settings?->reward_coin_piastres;
        $balances = $this->wallet->balances($user);
        if ($percent < 0 || $percent >= 100 || $rate < 0) {
            throw new \DomainException('Invalid course redemption policy.');
        }
        $capacity = $rate > 0 && !$enrollment ? intdiv(intdiv($price * $percent, 100), $rate) : 0;
        $coins = min($balances['reward'], $capacity);
        $discount = $coins * $rate;
        $contract = $this->plans->snapshot($plan);
        unset($contract['purchased_at']);

        return [
            'course_id' => (int) $course->id, 'course_revision' => $course->checkoutRevision(),
            'channel' => 'direct', 'funding_mode' => 'course_payment', 'currency' => 'EGP',
            'access_plan_code' => $plan->code, 'mode' => $input['mode'] ?? 'purchase',
            'required_feature' => $input['required_feature'] ?? null,
            'original_price' => $price, 'final_price' => $price - $discount, 'discount_amount' => $discount,
            'reward_coin_piastres' => $rate, 'reward_discount_percent' => $percent,
            'plan_contract' => $contract, 'enrollment_id' => $enrollment?->id,
            'enrollment_order_id' => $enrollment?->access_plan_order_id,
            'allocation' => ['reward_coins' => $coins, 'paid_coins' => 0],
            'reward_opportunity_coins' => $capacity - $coins,
            'reward_balance' => $balances['reward'], 'remaining_reward_balance' => $balances['reward'] - $coins,
            'purchased_balance' => $balances['paid'], 'remaining_purchased_balance' => $balances['paid'],
            'deficit' => 0, 'selected_package' => null, 'recommended_packages' => [],
        ];
    }

    public static function priceInPiastres(CourseAccessPlan $plan, ?CourseEnrollment $enrollment): ?int
    {
        if ($plan->price_egp === null) {
            return null;
        }

        $price = Money::ofEgp($plan->price_egp)->toCents();
        $previousOrder = $enrollment?->accessPlanOrder ?? $enrollment?->order;
        if ($previousOrder && $previousOrder->payment_method !== Order::PAYMENT_METHOD_COURSE_CODE) {
            $previous = $enrollment->access_plan_snapshot['price_egp'] ?? null;
            if ($previous === null) {
                return null;
            }
            $price -= Money::ofEgp($previous)->toCents();
        }

        return $price > 0 ? $price : null;
    }
}
