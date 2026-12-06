<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\CoinTaskRejected;
use App\Models\CoinEarningMethod;
use App\Models\User;
use App\Models\UserCoinTaskAttempt;
use App\Services\CoinTaskService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class CommerceQuotaMysqlTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (! filter_var(env('ROKN_REQUIRE_MYSQL_CONTRACT_TEST'), FILTER_VALIDATE_BOOL)) {
            self::markTestSkipped('This test requires a local MySQL test database.');
        }
        $writer = DB::connection();
        self::assertTrue(app()->environment('testing'));
        self::assertSame('mysql', $writer->getDriverName());
        self::assertMatchesRegularExpression('/(?:^|_)test(?:_|$)/i', $writer->getDatabaseName());
        config(['database.connections.quota_reader' => [
            ...$writer->getConfig(), 'isolation_level' => 'REPEATABLE READ',
        ]]);
    }

    public function test_two_learners_cannot_both_claim_the_last_campaign_reward(): void
    {
        $winner = $this->learner();
        $learner = $this->learner();
        $method = CoinEarningMethod::query()->create([
            'title_ar' => 'متابعة', 'title_en' => 'Follow', 'coins_amount' => 1,
            'action_key' => 'follow_instagram', 'campaign_key' => (string) Str::uuid(),
            'is_active' => true, 'total_claim_limit' => 1, 'requires_external_visit' => true,
        ]);
        foreach ([$winner, $learner] as $student) {
            UserCoinTaskAttempt::create(['user_id' => $student->id, 'coin_earning_method_id' => $method->id,
                'public_id' => (string) Str::uuid(), 'started_at' => now(), 'status' => 'started']);
        }
        $claims = app(CoinTaskService::class);
        try {
            $this->afterConcurrentCommit(
                fn () => $claims->claim($winner, $method->id),
                function () use ($claims, $learner, $method): void {
                    try {
                        $claims->claim(User::findOrFail($learner->id), $method->id);
                        self::fail('The losing learner received the last campaign reward twice.');
                    } catch (CoinTaskRejected $exception) {
                        self::assertSame(CoinTaskRejected::TASK_QUOTA_REACHED, $exception->reason);
                    }
                }
            );
            self::assertSame(1, $method->userEarnings()->count());
            self::assertSame(0, (int) $learner->fresh()->wallet_reward_coins);
        } finally {
            DB::table('users')->whereIn('id', [$winner->id, $learner->id])->delete();
            $method->forceDelete();
        }
    }

    private function learner(): User
    {
        return User::query()->forceCreate(['name' => 'Quota fixture', 'role' => 'client', 'active' => true]);
    }

    private function afterConcurrentCommit(callable $winner, callable $loser): void
    {
        $original = DB::getDefaultConnection();
        $reader = DB::connection('quota_reader');
        try {
            $reader->beginTransaction();
            // A consistent read may already exist when the financial command
            // takes its aggregate lock inside the surrounding transaction.
            $reader->table('users')->count();
            $winner();
            DB::setDefaultConnection('quota_reader');
            $loser();
        } finally {
            DB::setDefaultConnection($original);
            if ($reader->transactionLevel()) {
                $reader->rollBack();
            }
            DB::purge('quota_reader');
        }
    }
}
