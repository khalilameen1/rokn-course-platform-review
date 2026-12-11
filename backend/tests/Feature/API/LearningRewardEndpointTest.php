<?php

declare(strict_types=1);

namespace Tests\Feature\API;

use App\Models\RewardRule;
use App\Services\LearningRewardService;
use App\Services\WalletService;
use App\Support\BusinessClock;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class LearningRewardEndpointTest extends ApiTestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_weekly_checkin_reward_is_dashboard_driven_and_idempotent(): void
    {
        DB::table('settings')->update(['reward_balance_cap' => 1000]);
        DB::table('reward_rules')->where('event_key', 'daily_checkin')->update([
            'coins_amount' => 1,
            'rolling_30_day_cap' => 30,
        ]);
        DB::table('reward_rules')->where('event_key', 'streak_milestone')->update([
            'interval_count' => 7,
            'coins_amount' => 25,
            'rolling_30_day_cap' => 100,
        ]);
        DB::table('wallet_transactions')->where('user_id', $this->user->id)->delete();
        $this->user->forceFill([
            'wallet_coins' => 0,
            'wallet_reward_coins' => 0,
            'wallet_purchased_coins' => 0,
        ])->save();
        $token = $this->user->generateApiToken();
        $start = Carbon::parse('2026-08-01 12:00:00');

        for ($day = 0; $day < 7; $day++) {
            Carbon::setTestNow($start->copy()->addDays($day));
            $response = $this->withToken($token)->postJson('/api/v1/rewards/daily')->assertOk();
            if ($day === 6) {
                $response
                    ->assertJsonPath('data.current_streak_days', 7)
                    ->assertJsonPath('data.streak_awarded', 25)
                    ->assertJsonPath('data.reward_balance', 32);
            }
        }

        $this->withToken($token)->postJson('/api/v1/rewards/daily')
            ->assertOk()
            ->assertJsonPath('data.streak_awarded', 0)
            ->assertJsonPath('data.reward_balance', 32);

        $this->getJson('/api/v1/streaks')->assertOk()
            ->assertJsonPath('data.days_until_reward', 7);
        $this->assertSame(7, DB::table('user_reward_checkins')->count());
        $this->assertSame(7, DB::table('wallet_transactions')->where('category', 'daily_learning_reward')->count());
        $this->assertSame(1, DB::table('wallet_transactions')->where('category', 'streak_reward')->count());
    }

    public function test_a_preexisting_interval_uses_the_same_period_in_configuration_countdown_and_credit(): void
    {
        DB::table('settings')->update(['reward_balance_cap' => 1200]);
        $rule = RewardRule::query()->where('event_key', 'streak_milestone')->firstOrFail();
        $rule->update([
            'interval_count' => 1,
            'coins_amount' => 25,
            'rolling_30_day_cap' => 100,
            'is_active' => true,
        ]);
        $this->withToken($this->user->generateApiToken());
        Carbon::setTestNow(Carbon::parse('2026-11-28 12:00', 'Africa/Cairo'));
        $this->getJson('/api/v1/economy-config')->assertOk()
            ->assertJsonPath('data.streak.days', 2);
        $this->postJson('/api/v1/rewards/daily')->assertOk()
            ->assertJsonPath('data.streak_awarded', 0)
            ->assertJsonPath('data.next_streak_reward_at', 1);
        $this->getJson('/api/v1/streaks')->assertOk()
            ->assertJsonPath('data.current_streak', 1)
            ->assertJsonPath('data.days_until_reward', 1);

        Carbon::setTestNow(Carbon::parse('2026-11-29 12:00', 'Africa/Cairo'));
        $this->postJson('/api/v1/rewards/daily')->assertOk()
            ->assertJsonPath('data.streak_awarded', 25)
            ->assertJsonPath('data.next_streak_reward_at', 2);
        $this->getJson('/api/v1/streaks')->assertOk()
            ->assertJsonPath('data.current_streak', 2)
            ->assertJsonPath('data.days_until_reward', 2);
    }

    public function test_crossing_midnight_after_recording_a_checkin_keeps_its_milestone(): void
    {
        $rule = RewardRule::where('event_key', 'streak_milestone')->firstOrFail();
        $rule->update(['interval_count' => 2, 'coins_amount' => 25, 'is_active' => true]);
        $this->withToken($this->user->generateApiToken());
        Carbon::setTestNow(Carbon::parse('2026-11-27 12:00', 'Africa/Cairo'));
        $this->postJson('/api/v1/rewards/daily')->assertOk();
        Carbon::setTestNow(Carbon::parse('2026-11-28 23:59:59', 'Africa/Cairo'));
        DB::listen(static function ($query): void {
            if (str_starts_with($query->sql, 'insert') && str_contains($query->sql, 'user_reward_checkins')) {
                Carbon::setTestNow(Carbon::parse('2026-11-29 00:00:01', 'Africa/Cairo'));
            }
        });
        $this->postJson('/api/v1/rewards/daily')->assertOk()
            ->assertJsonPath('data.current_streak_days', 2)
            ->assertJsonPath('data.streak_awarded', 25);
    }

    public function test_sunday_includes_saturdays_visit_and_counts_down_to_the_configured_reward(): void
    {
        $rule = RewardRule::where('event_key', 'streak_milestone')->firstOrFail();
        $rule->update(['interval_count' => 4, 'coins_amount' => 25, 'is_active' => true]);
        $this->withToken($this->user->generateApiToken());
        $path = '/api/v1/streaks';
        Carbon::setTestNow(Carbon::parse('2026-11-28 23:58', 'Africa/Cairo'));
        $this->postJson('/api/v1/rewards/daily')->assertOk();
        Carbon::setTestNow(Carbon::parse('2026-11-29 00:02', 'Africa/Cairo'));
        $this->getJson($path)->assertOk()
            ->assertJsonPath('data.current_streak', 1)
            ->assertJsonPath('data.week.days.6.has_streak', false);
        $this->postJson('/api/v1/rewards/daily')->assertOk();
        $this->getJson($path)->assertOk()
            ->assertJsonCount(7, 'data.week.days')
            ->assertJsonPath('data.week.days.5.date', '2026-11-28')
            ->assertJsonPath('data.week.days.5.has_streak', true)
            ->assertJsonPath('data.week.days.6.date', '2026-11-29')
            ->assertJsonPath('data.week.days.6.has_streak', true)
            ->assertJsonPath('data.current_streak', 2)
            ->assertJsonPath('data.days_until_reward', 2);
        $this->getJson('/api/v1/streaks?window=calendar_week')->assertOk()->assertJsonPath('data.week.start', '2026-11-23');

        Carbon::setTestNow(Carbon::parse('2026-12-01 12:00', 'Africa/Cairo'));
        $this->getJson($path)->assertOk()->assertJsonPath('data.current_streak', 0)
            ->assertJsonPath('data.days_until_reward', 4);
        $rule->update(['is_active' => false]);
        $this->getJson($path)->assertOk()->assertJsonPath('data.days_until_reward', null);
    }

    public function test_a_disabled_streak_reward_still_records_the_visit_without_promising_coins(): void
    {
        RewardRule::where('event_key', 'streak_milestone')->firstOrFail()->update([
            'coins_amount' => 10, 'rolling_30_day_cap' => 0, 'is_active' => true,
        ]);
        $this->withToken($this->user->generateApiToken())->postJson('/api/v1/rewards/daily')
            ->assertOk()->assertJsonPath('data.current_streak_days', 1)
            ->assertJsonPath('data.next_streak_reward_at', null);
        $this->getJson('/api/v1/streaks')->assertOk()
            ->assertJsonPath('data.days_until_reward', null)->assertJsonPath('data.checked_in_today', true);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('studyWalletRoom')]
    public function test_one_heartbeat_reports_every_credit_it_committed(int $room, int $expected): void
    {
        DB::table('settings')->update(['reward_balance_cap' => $room]);
        RewardRule::where('event_key', 'study_session')->firstOrFail()->update([
            'is_active' => true, 'interval_count' => 1, 'coins_amount' => 10, 'daily_cap' => 20, 'rolling_30_day_cap' => 20,
        ]);
        DB::table('wallet_transactions')->where('user_id', $this->user->id)->delete();
        $this->user->forceFill(['wallet_coins' => 0, 'wallet_reward_coins' => 0, 'wallet_purchased_coins' => 0])->save();
        $rewards = app(LearningRewardService::class);
        $rewards->recordStudy($this->user, 50);
        $result = $rewards->recordStudy($this->user, 80);
        self::assertSame($expected, $result['awarded']);
        self::assertSame($expected, (int) $result['reward_balance']);
        self::assertNotNull($result['transaction_id']);
        self::assertSame(intdiv($expected, 10), $result['rewarded_slots_today']);
    }

    public static function studyWalletRoom(): array
    {
        return ['both slots fit' => [20, 20], 'only the first fits' => [10, 10]];
    }

    public function test_daily_reward_cap_holds_until_the_utc_instant_of_cairo_calendar_expiry(): void
    {
        config()->set('learner_contracts.business_calendar.timezone', 'Africa/Cairo');
        DB::table('settings')->update(['reward_balance_cap' => 1000]);
        DB::table('reward_rules')->where('event_key', 'daily_checkin')->update([
            'coins_amount' => 10,
            'rolling_30_day_cap' => 30,
        ]);
        DB::table('wallet_transactions')->where('user_id', $this->user->id)->delete();
        $this->user->forceFill([
            'wallet_coins' => 0,
            'wallet_reward_coins' => 0,
            'wallet_purchased_coins' => 0,
        ])->save();

        $grantedAt = CarbonImmutable::parse('2026-10-10 00:15:00', 'Africa/Cairo');
        Carbon::setTestNow($grantedAt);
        app(WalletService::class)->credit(
            (int) $this->user->id,
            25,
            'daily_learning_reward',
            'earlier-reward'
        );
        $lastCappedSecond = $grantedAt->addDays(30);
        self::assertSame('2026-11-08 22:15:00', $lastCappedSecond->utc()->toDateTimeString());

        Carbon::setTestNow($lastCappedSecond->startOfDay()->subSecond());
        $this->withToken($this->user->generateApiToken());
        $this->postJson('/api/v1/rewards/daily')->assertOk()
            ->assertJsonPath('data.awarded', 0)
            ->assertJsonPath('data.current_streak_days', 1);

        Carbon::setTestNow($lastCappedSecond->startOfDay());
        $this->postJson('/api/v1/rewards/daily')->assertOk()
            ->assertJsonPath('data.awarded', 0)
            ->assertJsonPath('data.current_streak_days', 2);

        Carbon::setTestNow($lastCappedSecond);
        $this->postJson('/api/v1/rewards/daily')->assertOk()->assertJsonPath('data.awarded', 0);

        Carbon::setTestNow($lastCappedSecond->addSecond());
        $this->postJson('/api/v1/rewards/daily')->assertOk()
            ->assertJsonPath('data.awarded', 10)
            ->assertJsonPath('data.reward_balance', 35);
        $this->postJson('/api/v1/rewards/daily')->assertOk()->assertJsonPath('data.awarded', 0);

        self::assertSame(2, DB::table('user_reward_checkins')->where('user_id', $this->user->id)->count());
        self::assertSame(2, DB::table('wallet_transactions')->where('category', 'daily_learning_reward')->count());
    }

    public function test_study_day_finishes_its_frozen_contract_after_the_rule_is_disabled(): void
    {
        $firstStudyDay = Carbon::parse('2026-08-01 12:00:00', 'UTC');
        Carbon::setTestNow($firstStudyDay);
        DB::table('settings')->update(['reward_balance_cap' => 1000]);
        $rule = RewardRule::query()->where('event_key', 'study_session')->firstOrFail();
        $rule->forceFill([
            'coins_amount' => 10,
            'interval_count' => 1,
            'daily_cap' => 20,
            'rolling_30_day_cap' => 200,
            'is_active' => true,
        ])->save();
        DB::table('wallet_transactions')->where('user_id', $this->user->id)->delete();
        $this->user->forceFill([
            'wallet_coins' => 0,
            'wallet_reward_coins' => 0,
            'wallet_purchased_coins' => 0,
        ])->save();

        $rewards = app(LearningRewardService::class);
        $firstHalf = $rewards->recordStudy($this->user, 30);
        self::assertSame(30, $firstHalf['qualified_seconds_today']);
        self::assertSame(0, $firstHalf['awarded']);

        $rule->forceFill(['is_active' => false])->save();

        $secondHalf = $rewards->recordStudy($this->user, 30);
        self::assertSame(60, $secondHalf['qualified_seconds_today']);
        self::assertSame(1, $secondHalf['rewarded_slots_today']);
        self::assertSame(10, $secondHalf['awarded']);
        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $this->user->id,
            'category' => 'study_reward',
            'amount' => 10,
        ]);

        Carbon::setTestNow($firstStudyDay->copy()->addDay());
        $nextDay = $rewards->recordStudy($this->user, 60);
        self::assertSame(0, $nextDay['awarded']);
        $this->assertDatabaseMissing('user_daily_learning_activities', [
            'user_id' => $this->user->id,
            'activity_date' => BusinessClock::now()->toDateString(),
        ]);
    }
}
