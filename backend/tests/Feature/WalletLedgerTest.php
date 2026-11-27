<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\WalletTransaction;
use App\Services\WalletService;
use Illuminate\Support\Str;
use Tests\Support\LearningPlatformTestCase;

final class WalletLedgerTest extends LearningPlatformTestCase
{
    public function test_wallet_is_idempotent_and_rejects_conflicting_replays(): void
    {
        $user = $this->user(['wallet_coins' => 200, 'wallet_purchased_coins' => 100, 'wallet_reward_coins' => 100]);
        $wallet = app(WalletService::class);

        $credit = $wallet->credit(
            $user->id,
            50,
            'test_credit',
            'wallet-test-credit',
            null,
            [],
            WalletTransaction::BUCKET_PAID
        );
        $replay = $wallet->credit(
            $user->id,
            50,
            'test_credit',
            'wallet-test-credit',
            null,
            [],
            WalletTransaction::BUCKET_PAID
        );

        self::assertSame($credit->id, $replay->id);
        self::assertSame(2, WalletTransaction::query()->count());

        $this->expectException(\UnexpectedValueException::class);
        $wallet->credit(
            $user->id,
            51,
            'test_credit',
            'wallet-test-credit',
            null,
            [],
            WalletTransaction::BUCKET_PAID
        );
    }

    public function test_wallet_keeps_paid_and_reward_attribution_on_debit(): void
    {
        $user = $this->user(['wallet_coins' => 200, 'wallet_purchased_coins' => 100, 'wallet_reward_coins' => 100]);

        $transaction = app(WalletService::class)->debit(
            $user->id,
            120,
            'course_purchase',
            'wallet-test-debit',
            null,
            [],
            40
        );

        self::assertSame(80, $transaction->paid_amount);
        self::assertSame(40, $transaction->reward_amount);
        self::assertSame(80, $transaction->balance_after);
        self::assertSame(20, $transaction->paid_balance_after);
        self::assertSame(60, $transaction->reward_balance_after);
    }

    public function test_wallet_rejects_a_projection_that_disagrees_with_its_ledger_tail(): void
    {
        $user = $this->user([
            'wallet_coins' => 100,
            'wallet_purchased_coins' => 40,
            'wallet_reward_coins' => 60,
        ]);
        $wallet = app(WalletService::class);
        $wallet->debit($user->id, 10, 'course_purchase', 'wallet-ledger-tail');

        $user->forceFill([
            'wallet_coins' => 95,
            'wallet_reward_coins' => 55,
        ])->save();

        $this->expectException(\LogicException::class);
        $wallet->credit(
            $user->id,
            1,
            'test_credit',
            'wallet-ledger-tail-next',
            null,
            [],
            WalletTransaction::BUCKET_REWARD
        );
    }

    public function test_wallet_requires_a_non_empty_idempotency_key(): void
    {
        $user = $this->user();

        $this->expectException(\InvalidArgumentException::class);
        app(WalletService::class)->credit(
            $user->id,
            1,
            'test_credit',
            '   ',
            null,
            [],
            WalletTransaction::BUCKET_REWARD
        );
    }

    public function test_wallet_refund_replay_returns_the_original_credit_after_allocation_is_consumed(): void
    {
        $user = $this->user([
            'wallet_coins' => 100,
            'wallet_purchased_coins' => 40,
            'wallet_reward_coins' => 60,
        ]);
        $wallet = app(WalletService::class);
        $debit = $wallet->debit(
            $user->id,
            100,
            'course_purchase',
            'wallet-refund-original-debit'
        );

        $refund = $wallet->refundDebit(
            $user->id,
            100,
            'course_purchase_refund',
            'wallet-refund-replay',
            $debit
        );
        $replay = $wallet->refundDebit(
            $user->id,
            100,
            'course_purchase_refund',
            'wallet-refund-replay',
            $debit
        );

        self::assertSame($refund->id, $replay->id);
        self::assertSame(60, (int) $refund->reward_amount);
        self::assertSame(40, (int) $refund->paid_amount);
        self::assertSame(100, (int) $user->fresh()->wallet_coins);
        self::assertSame(3, WalletTransaction::query()->count());
    }

    public function test_wallet_refund_cannot_exceed_the_unrefunded_debit_allocation(): void
    {
        $user = $this->user([
            'wallet_coins' => 100,
            'wallet_purchased_coins' => 40,
            'wallet_reward_coins' => 60,
        ]);
        $wallet = app(WalletService::class);
        $debit = $wallet->debit(
            $user->id,
            100,
            'course_purchase',
            'wallet-refund-partial-debit'
        );
        $wallet->refundDebit(
            $user->id,
            70,
            'course_purchase_refund',
            'wallet-refund-partial-first',
            $debit
        );

        $this->expectException(\InvalidArgumentException::class);
        $wallet->refundDebit(
            $user->id,
            31,
            'course_purchase_refund',
            'wallet-refund-partial-overrun',
            $debit
        );
    }

    public function test_wallet_refund_requires_a_persisted_original_debit(): void
    {
        $user = $this->user([
            'wallet_coins' => 0,
            'wallet_purchased_coins' => 0,
            'wallet_reward_coins' => 0,
        ]);
        $forgedDebit = new WalletTransaction([
            'public_id' => (string) Str::uuid(),
            'user_id' => $user->id,
            'direction' => WalletTransaction::DIRECTION_DEBIT,
            'amount' => 100,
            'paid_amount' => 100,
            'reward_amount' => 0,
        ]);

        $this->expectException(\InvalidArgumentException::class);
        app(WalletService::class)->refundDebit(
            $user->id,
            100,
            'course_purchase_refund',
            'wallet-refund-forged-debit',
            $forgedDebit
        );
    }
}
