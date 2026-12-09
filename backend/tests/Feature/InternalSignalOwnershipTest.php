<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\ProcessInternalSignal;
use App\Models\InternalSignal;
use App\Models\RewardRule;
use App\Services\CourseAccessPlanService;
use App\Services\CurriculumCompletionService;
use App\Services\InternalSignalHandler;
use App\Services\InternalSignalService;
use App\Services\LearningAchievementSignalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

final class InternalSignalOwnershipTest extends TestCase
{
    use RefreshDatabase;

    public function test_fast_worker_keeps_its_own_retry_deadline_after_dispatch_returns(): void
    {
        config(['queue.default' => 'sync']);
        $signal = InternalSignal::create([
            'type' => 'unknown.type', 'signal_key' => hash('sha256', 'signal-retry'),
            'payload' => [], 'payload_fingerprint' => hash('sha256', '[]'),
            'status' => InternalSignal::STATUS_PENDING, 'available_at' => now(),
        ]);

        $this->artisan('internal-signals:maintain')->assertSuccessful();

        self::assertSame(1, $signal->refresh()->attempts);
        self::assertSame(InternalSignal::STATUS_PENDING, $signal->status);
        self::assertNull($signal->dispatched_at);
        $this->travel(16)->seconds();
        $this->artisan('internal-signals:maintain')->assertSuccessful();
        self::assertSame(2, $signal->refresh()->attempts);
    }

    public function test_exhausted_signals_survive_maintenance_and_only_an_explicit_replay_reopens_them(): void
    {
        Queue::fake();
        $signals = app(InternalSignalService::class);
        $signal = $signals->record('unknown.type', 'test-event', ['event_id' => 9]);
        $process = fn () => (new ProcessInternalSignal($signal->id))
            ->handle(app(InternalSignalHandler::class));
        $process();
        self::assertSame(InternalSignal::STATUS_PENDING, $signal->refresh()->status);
        $signal->update(['available_at' => now(), 'attempts' => InternalSignal::MAX_ATTEMPTS - 1]);
        $process();
        self::assertSame(InternalSignal::STATUS_FAILED, $signal->refresh()->status);
        $signal->update(['status' => InternalSignal::STATUS_PROCESSING, 'locked_at' => now()->subHour(), 'attempts' => 200]);
        Queue::fake();
        $this->artisan('internal-signals:maintain', ['--prune' => 200])->assertSuccessful();
        $signals->record('unknown.type', 'test-event', ['event_id' => 9]);
        $process();
        Queue::assertNothingPushed();
        self::assertSame(InternalSignal::STATUS_FAILED, $signal->refresh()->status);
        self::assertSame(200, $signal->attempts);
        self::assertSame(['event_id' => 9], $signal->payload);
        $this->artisan('internal-signals:maintain', ['--retry' => $signal->id])->assertSuccessful();
        self::assertSame(0, $signal->refresh()->attempts);
        $this->artisan('internal-signals:maintain')->assertSuccessful();
        Queue::assertPushed(ProcessInternalSignal::class, 1);
    }

    public function test_generic_delivery_is_independent_of_learning_and_keeps_strict_replay_identity(): void
    {
        Queue::fake();
        foreach ([CurriculumCompletionService::class, CourseAccessPlanService::class,
            LearningAchievementSignalService::class] as $dependency) {
            $this->app->bind($dependency, static fn () => throw new \LogicException('Unexpected generic-signal dependency'));
        }
        $signals = app(InternalSignalService::class);
        $first = $signals->record('ai_usage.settled', 'event:9', ['event_id' => 9, 'facts' => ['b' => 2, 'a' => 1]]);
        $replay = $signals->record('ai_usage.settled', 'event:9', ['facts' => ['a' => 1, 'b' => 2], 'event_id' => 9]);
        self::assertSame($first->id, $replay->id);
        self::assertSame(1, InternalSignal::query()->count());
        $this->expectException(\UnexpectedValueException::class);
        $signals->record('ai_usage.settled', 'event:9', ['event_id' => 10]);
    }

    public function test_a_learning_achievement_captures_its_reward_once_and_never_adopts_a_later_rule(): void
    {
        Queue::fake();
        $rule = RewardRule::query()->updateOrCreate(['event_key' => 'first_project_passed'], [
            'title_ar' => 'First project', 'coins_amount' => 50, 'interval_count' => 1,
            'rolling_30_day_cap' => 50, 'is_active' => true,
        ]);
        Cache::forget('reward-rule:active:v2:first_project_passed');
        $signals = app(LearningAchievementSignalService::class);
        $payload = ['user_id' => 42, 'project_id' => 7, 'course_id' => 3,
            'reward_contract' => ['rule_id' => 0, 'coins_amount' => 900, 'rolling_30_day_cap' => 900]];
        // Compare both snapshots as read from the database. MySQL can reorder JSON object keys on storage.
        $first = $signals->record('project.passed.first_reward', 'user:42:project:7', $payload)->refresh();
        self::assertSame(50, data_get($first->payload, 'reward_contract.coins_amount'));
        $rule->update(['coins_amount' => 200, 'rolling_30_day_cap' => 200]);
        Cache::forget('reward-rule:active:v2:first_project_passed');
        $replay = $signals->record('project.passed.first_reward', 'user:42:project:7', $payload)->refresh();
        self::assertSame($first->id, $replay->id);
        self::assertSame($first->payload_fingerprint, $replay->payload_fingerprint);
        self::assertSame($first->payload, $replay->payload);
        self::assertSame(1, InternalSignal::query()->count());
    }
}
