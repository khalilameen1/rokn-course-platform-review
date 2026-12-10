<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Setting;
use App\Models\User;
use App\Models\WalletTransaction;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

final readonly class WalletQueryService
{
    public function __construct(private WalletService $wallet) {}

    /**
     * @return array<string, mixed>
     */
    public function summary(User $user): array
    {
        try {
            $setting = Cache::remember('wallet:public-settings:v2', 30, fn () => Setting::query()->first()
            ) ?? new Setting;
        } catch (Throwable) {
            $setting = Setting::query()->firstOrNew([]);
        }

        // A read must never queue behind, or block, wallet writers, which
        // serialize on the user row with FOR UPDATE. balances() already reads
        // the projection and its ledger tail in one statement. Plain reads in
        // one transaction share InnoDB's REPEATABLE READ snapshot (taken at
        // the first read), so the recent lists describe that same committed
        // wallet state without taking any lock.
        [$balances, $recent, $rewardRecent] = DB::transaction(function () use ($user): array {
            $balances = $this->wallet->balances($user);
            $recent = WalletTransaction::query()
                ->where('user_id', $user->id)
                ->latest('id')
                ->limit(10)
                ->get()
                ->map(fn (WalletTransaction $transaction): array => $this->payload($transaction));

            // Reward history must not disappear behind unrelated paid top-ups.
            // For mixed debits expose only the reward portion, not the full price.
            $rewardRecent = WalletTransaction::query()
                ->where('user_id', $user->id)
                ->where('reward_amount', '>', 0)
                ->latest('id')->limit(10)->get()
                ->map(function (WalletTransaction $transaction): array {
                    $item = $this->payload($transaction, true);

                    return [
                        'id' => $item['id'],
                        'direction' => $item['direction'],
                        'category' => $item['category'],
                        'label_ar' => $item['label_ar'],
                        'label_en' => $item['label_en'],
                        'amount' => (int) $transaction->reward_amount,
                        'occurred_at' => $item['occurred_at'],
                    ];
                });

            return [$balances, $recent, $rewardRecent];
        });

        $totalBalance = $balances['total'];
        $purchasedBalance = $balances['paid'];
        $rewardBalance = $balances['reward'];
        $rewardContributionCap = max(0, (int) ($setting->max_reward_contribution_per_course ?? LearningRewardConfigurationService::DEFAULT_REWARD_CONTRIBUTION_PER_COURSE));
        $courseSpendableBalance = $purchasedBalance + min($rewardBalance, $rewardContributionCap);

        return [
            'balance' => $totalBalance,
            'total_balance' => $totalBalance,
            'purchased_balance' => $purchasedBalance,
            'reward_balance' => $rewardBalance,
            'course_spendable_balance' => $courseSpendableBalance,
            'reward_contribution_cap_per_course' => $rewardContributionCap,
            'max_course_promotion_percent' => CoursePromotionPolicy::effectivePercent($setting->max_course_promotion_percent),
            'course_quote_required' => true,
            'breakdown' => [
                'total_balance' => $totalBalance,
                'purchased_balance' => $purchasedBalance,
                'reward_balance' => $rewardBalance,
                'course_spendable_balance' => $courseSpendableBalance,
                'reward_contribution_cap_per_course' => $rewardContributionCap,
            ],
            'spend_policy' => 'reward_first_then_paid',
            'coin_rules' => $setting->how_to_use_coins,
            'currency_type' => 'rokn_coins',
            'is_withdrawable' => false,
            'recent_transactions' => $recent,
            'rewards' => [
                'balance' => $rewardBalance,
                'help' => $setting->rewards_help,
                'recent_transactions' => $rewardRecent,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function transactions(User $user, int $perPage, bool $rewardsOnly = false): array
    {
        $transactions = WalletTransaction::query()
            ->where('user_id', $user->id)
            ->when($rewardsOnly, fn ($query) => $query->where('reward_amount', '>', 0))
            ->latest('id')
            ->paginate($perPage);

        return [
            'transactions' => $transactions->getCollection()
                ->map(fn (WalletTransaction $item): array => $this->payload($item, $rewardsOnly)),
            'pagination' => [
                'current_page' => $transactions->currentPage(),
                'last_page' => $transactions->lastPage(),
                'per_page' => $transactions->perPage(),
                'total' => $transactions->total(),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(WalletTransaction $transaction, bool $rewardsOnly = false): array
    {
        $labels = $rewardsOnly && $transaction->category === 'course_purchase' && $transaction->direction === WalletTransaction::DIRECTION_DEBIT
            ? ['ar' => 'خصم على اشتراك كورس', 'en' => 'Course subscription discount']
            : $this->transactionLabels($transaction);

        return [
            'id' => $transaction->public_id,
            'direction' => $transaction->direction,
            'category' => $transaction->category,
            'label_ar' => $labels['ar'],
            'label_en' => $labels['en'],
            'bucket' => $transaction->bucket,
            'amount' => $transaction->amount,
            'paid_coins' => $transaction->paid_amount,
            'reward_coins' => $transaction->reward_amount,
            'balance_after' => $transaction->balance_after,
            'purchased_balance_after' => $transaction->paid_balance_after,
            'reward_balance_after' => $transaction->reward_balance_after,
            'source' => $transaction->source_type ? [
                'type' => class_basename($transaction->source_type),
                'id' => $transaction->source_id,
            ] : null,
            'metadata' => $transaction->metadata,
            'occurred_at' => $transaction->occurred_at?->toIso8601String(),
        ];
    }

    /** @return array{ar:string,en:string} */
    private function transactionLabels(WalletTransaction $transaction): array
    {
        return match ((string) $transaction->category) {
            'package_purchase' => ['ar' => 'شحن رصيد', 'en' => 'Balance top-up'],
            'welcome_bonus' => ['ar' => 'مكافأة الترحيب', 'en' => 'Welcome gift'],
            'task_reward' => ['ar' => 'مكافأة مهمة', 'en' => 'Task reward'],
            'daily_learning_reward' => ['ar' => 'مكافأة يومية', 'en' => 'Daily reward'],
            'streak_reward' => ['ar' => 'مكافأة الاستمرارية', 'en' => 'Streak reward'],
            'study_reward' => ['ar' => 'مكافأة التعلّم', 'en' => 'Learning reward'],
            'first_project_reward' => ['ar' => 'مكافأة أول مشروع', 'en' => 'First project reward'],
            'course_completion_reward' => ['ar' => 'مكافأة إتمام كورس', 'en' => 'Course completion reward'],
            'course_purchase' => ['ar' => 'فتح كورس', 'en' => 'Course access'],
            'course_full_track_upgrade' => ['ar' => 'ترقية دعم الكورس', 'en' => 'Course support upgrade'],
            CourseOrderCompensation::CATEGORY => ['ar' => 'تعويض خدمة الكورس', 'en' => 'Course service compensation'],
            'package_reversal' => ['ar' => 'مراجعة عملية شحن', 'en' => 'Top-up review'],
            'package_reversal_resolution' => ['ar' => 'تسوية عملية شحن', 'en' => 'Top-up resolution'],
            default => $transaction->direction === WalletTransaction::DIRECTION_CREDIT
                ? ['ar' => 'إضافة إلى الرصيد', 'en' => 'Balance credit']
                : ['ar' => 'استخدام من الرصيد', 'en' => 'Balance debit'],
        };
    }
}
