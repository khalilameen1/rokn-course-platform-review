<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CoinEarningMethod;
use App\Models\Setting;
use App\Models\User;
use App\Models\UserCoinEarning;
use App\Services\WalletQueryService;
use App\Services\WalletService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Query\Grammars\MySqlGrammar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class RewardsProjectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_reward_history_excludes_paid_topups_and_uses_only_the_reward_part_of_a_debit(): void
    {
        $user = $this->student('wallet@example.test');
        $wallet = app(WalletService::class);
        $wallet->credit($user->id, 50, 'welcome_bonus', 'welcome-test');
        $wallet->credit($user->id, 200, 'package_purchase', 'paid-test', bucket: 'paid');
        $wallet->debit($user->id, 100, 'course_purchase', 'course-test', maxRewardAmount: 20);
        for ($index = 0; $index < 12; $index++) {
            $wallet->credit($user->id, 1, 'package_purchase', 'paid-'.$index, bucket: 'paid');
        }
        $history = app(WalletQueryService::class)->transactions($user, 1, true);
        self::assertSame(2, $history['pagination']['total']);
        self::assertSame(20, $history['transactions']->sole()['reward_coins']);
        self::assertSame(100, $history['transactions']->sole()['amount']);
        $snapshot = app(WalletQueryService::class)->summary($user);
        self::assertSame(30, $snapshot['rewards']['balance']);
        self::assertSame(162, $snapshot['total_balance']);
        self::assertCount(10, $snapshot['recent_transactions']);
        $rewards = $snapshot['rewards']['recent_transactions']->all();
        self::assertCount(2, $rewards);
        self::assertSame(20, $rewards[0]['amount']);
        self::assertSame('خصم على اشتراك كورس', $rewards[0]['label_ar']);
        self::assertSame('مكافأة الترحيب', $rewards[1]['label_ar']);
        self::assertArrayNotHasKey('paid_coins', $rewards[0]);
        self::assertSame('debit', $rewards[0]['direction']);
        self::assertSame('welcome_bonus', $rewards[1]['category']);
        self::assertSame(50, $rewards[1]['amount']);
    }

    public function test_reward_history_and_summary_show_the_same_mixed_debit_and_refund(): void
    {
        $user = $this->student('reward-refund-history@example.test');
        $wallet = app(WalletService::class);
        $wallet->credit($user->id, 50, 'welcome_bonus', 'reward-history-welcome');
        $wallet->credit($user->id, 200, 'package_purchase', 'reward-history-paid', bucket: 'paid');
        $debit = $wallet->debit($user->id, 100, 'course_purchase', 'reward-history-debit', maxRewardAmount: 20);
        $refund = $wallet->refundDebit($user->id, 100, 'course_purchase_refund', 'reward-history-refund', $debit);
        $wallet->debit($user->id, 10, 'package_reversal', 'reward-history-paid-reversal', maxRewardAmount: 0);

        $this->actingAs($user, 'api');
        $this->getJson('/api/v1/wallet/transactions?bucket=reward&per_page=1')->assertOk()
            ->assertJsonPath('data.pagination.total', 3)
            ->assertJsonPath('data.transactions.0.id', $refund->public_id)
            ->assertJsonPath('data.transactions.0.amount', 100)
            ->assertJsonPath('data.transactions.0.reward_coins', 20)
            ->assertJsonPath('data.transactions.0.direction', 'credit');
        $this->getJson('/api/v1/wallet/transactions?bucket=reward&per_page=1&page=2')->assertOk()
            ->assertJsonPath('data.transactions.0.id', $debit->public_id)
            ->assertJsonPath('data.transactions.0.amount', 100)
            ->assertJsonPath('data.transactions.0.reward_coins', 20)
            ->assertJsonPath('data.transactions.0.direction', 'debit');
        $this->getJson('/api/v1/wallet')->assertOk()
            ->assertJsonPath('data.rewards.recent_transactions.0.id', $refund->public_id)
            ->assertJsonPath('data.rewards.recent_transactions.0.amount', 20)
            ->assertJsonPath('data.rewards.recent_transactions.1.id', $debit->public_id)
            ->assertJsonPath('data.rewards.recent_transactions.1.amount', 20);
    }

    public function test_wallet_history_rows_stay_on_the_snapshot_that_counted_them(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            self::markTestSkipped('This fixture coordinates two independent SQLite connections.');
        }

        $user = $this->student('concurrent-wallet-history@example.test');
        $wallet = app(WalletService::class);
        $firstReward = $wallet->credit($user->id, 40, 'welcome_bonus', 'snapshot-welcome');
        $paidOnly = $wallet->credit($user->id, 100, 'package_purchase', 'snapshot-topup', bucket: 'paid');
        $schema = DB::selectOne("select sql from sqlite_master where type = 'table' and name = 'wallet_transactions'")->sql;
        $database = tempnam(sys_get_temp_dir(), 'rokn-wallet-history-');
        self::assertIsString($database);
        $connection = ['driver' => 'sqlite', 'database' => $database, 'prefix' => '', 'foreign_key_constraints' => false];
        config(['database.connections.history_reader' => $connection, 'database.connections.history_writer' => $connection]);
        try {
            $reader = DB::connection('history_reader');
            $writer = DB::connection('history_writer');
            self::assertSame('wal', $reader->selectOne('PRAGMA journal_mode = WAL')->journal_mode);
            $reader->statement($schema);
            $reader->table('wallet_transactions')->insert([$firstReward->getRawOriginal(), $paidOnly->getRawOriginal()]);
            $laterReward = array_replace($firstReward->getRawOriginal(), [
                'id' => $paidOnly->id + 1,
                'public_id' => (string) Str::uuid(),
                'category' => 'daily_learning_reward',
                'idempotency_key' => 'snapshot-later-reward',
                'balance_after' => 180,
                'paid_balance_after' => 100,
                'reward_balance_after' => 80,
            ]);
            $inserted = false;
            DB::listen(static function (QueryExecuted $query) use (&$inserted, $writer, $laterReward): void {
                if ($inserted || $query->connectionName !== 'history_reader'
                    || ! str_contains($query->sql, 'count(*) as aggregate')
                    || ! str_contains($query->sql, 'wallet_transactions')) {
                    return;
                }
                $inserted = $writer->table('wallet_transactions')->insert($laterReward);
            });

            $this->actingAs($user->setConnection('history_reader'), 'api');
            $page = '/api/v1/wallet/transactions?bucket=reward&per_page=1';
            $snapshot = $this->getJson($page)->assertOk();
            self::assertTrue($inserted);
            $snapshot->assertJsonPath('data.pagination.total', 1)
                ->assertJsonPath('data.pagination.last_page', 1)
                ->assertJsonPath('data.transactions.0.id', $firstReward->public_id);

            $this->getJson($page)->assertOk()
                ->assertJsonPath('data.pagination.total', 2)
                ->assertJsonPath('data.pagination.last_page', 2)
                ->assertJsonPath('data.transactions.0.id', $laterReward['public_id']);
            $this->getJson($page.'&page=2')->assertOk()
                ->assertJsonPath('data.transactions.0.id', $firstReward->public_id);
        } finally {
            DB::purge('history_reader');
            DB::purge('history_writer');
            unlink($database);
        }
    }

    public function test_wallet_summary_exposes_balances_and_retires_the_fixed_course_cap(): void
    {
        Setting::query()->create(['max_course_promotion_percent' => 14])
            ->forceFill(['max_reward_contribution_per_course' => 5])->save();
        $user = $this->student('wallet-course-cap@example.test');
        $wallet = app(WalletService::class);
        $wallet->credit($user->id, 10, 'package_purchase', 'paid-cap', bucket: 'paid');
        $wallet->credit($user->id, 20, 'welcome_bonus', 'reward-cap');

        $this->actingAs($user, 'api')->getJson('/api/v1/wallet')->assertOk()
            ->assertJsonPath('data.breakdown', [
                'total_balance' => 30,
                'purchased_balance' => 10,
                'reward_balance' => 20,
            ])
            ->assertJsonPath('data.max_course_promotion_percent', 14)
            ->assertJsonPath('data.course_quote_required', true)
            ->assertJsonMissingPath('data.course_spendable_balance')
            ->assertJsonMissingPath('data.reward_contribution_cap_per_course')
            ->assertJsonMissingPath('data.spend_policy');
        $this->getJson('/api/v1/economy-config')->assertOk()
            ->assertJsonPath('data.max_course_promotion_percent', 14)
            ->assertJsonMissingPath('data.max_reward_contribution_per_course');
    }

    public function test_wallet_summary_is_a_plain_snapshot_read_without_row_locks(): void
    {
        $user = $this->student('wallet-read@example.test');
        app(WalletService::class)->credit($user->id, 40, 'welcome_bonus', 'welcome-read-test');

        // SQLite silently drops lock clauses, so compile with the production
        // MySQL grammar: a FOR UPDATE / LOCK IN SHARE MODE read would be
        // visible in the log and rejected by SQLite as a syntax error.
        $connection = DB::connection();
        $sqliteGrammar = $connection->getQueryGrammar();
        $connection->setQueryGrammar(new MySqlGrammar($connection));
        $connection->enableQueryLog();
        $connection->flushQueryLog();
        try {
            $snapshot = app(WalletQueryService::class)->summary($user);
            $queries = collect($connection->getQueryLog())->pluck('query');
        } finally {
            $connection->setQueryGrammar($sqliteGrammar);
        }

        self::assertSame(40, $snapshot['total_balance']);
        self::assertCount(1, $snapshot['recent_transactions']);
        self::assertTrue($queries->isNotEmpty());
        self::assertFalse($queries->contains(
            fn (string $sql): bool => str_contains(strtolower($sql), 'for update')
                || str_contains(strtolower($sql), 'lock in share mode')
                || str_contains(strtolower($sql), 'for share')
        ));
    }

    public function test_completed_tasks_remain_visible_after_the_campaign_ends_without_reopening_claims(): void
    {
        $user = $this->student('tasks@example.test');
        $method = CoinEarningMethod::query()->create([
            'title_ar' => 'تابع سلسلة التصميم', 'title_en' => 'Follow the design series',
            'coins_amount' => 30, 'action_key' => 'design_campaign', 'requires_external_visit' => false,
            'verification_delay_seconds' => 0, 'is_active' => false, 'sort_order' => 1,
            'ends_at' => now()->subDay(), 'total_claim_limit' => 1,
        ]);
        UserCoinEarning::query()->create(['user_id' => $user->id, 'coin_earning_method_id' => $method->id, 'amount' => 30]);
        $this->actingAs($user, 'api')->getJson('/api/v1/coin-earning-methods')->assertOk()
            ->assertJsonFragment(['id' => $method->id, 'task_state' => 'claimed']);
        self::assertFalse($method->isLearnerTask());
        self::assertFalse($method->hasClaimCapacity());
    }

    public function test_registration_and_welcome_are_not_manual_tasks(): void
    {
        $user = $this->student('automatic-tasks@example.test');
        foreach (CoinEarningMethod::AUTOMATIC_ACTION_KEYS as $action) {
            $method = CoinEarningMethod::query()->firstOrCreate(['action_key' => $action], [
                'title_ar' => 'ترحيب', 'title_en' => 'Welcome', 'coins_amount' => 50,
                'is_active' => true, 'requires_external_visit' => false,
            ]);
            self::assertFalse($method->isLearnerTask());
            $this->actingAs($user, 'api')->getJson('/api/v1/coin-earning-methods')
                ->assertOk()
                ->assertJsonMissing(['id' => $method->id]);
        }
    }

    private function student(string $email): User
    {
        return User::query()->forceCreate([
            'name' => 'Rewards Student', 'email' => $email, 'role' => 'client', 'active' => true,
            'wallet_coins' => 0, 'wallet_purchased_coins' => 0, 'wallet_reward_coins' => 0,
        ]);
    }
}
