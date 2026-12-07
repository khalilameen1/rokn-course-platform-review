<?php

declare(strict_types=1);

namespace Tests\Feature\API;

use App\Http\Middleware\WebsiteVisitorCount;
use App\Models\Bill;
use App\Models\Course;
use App\Models\CourseAccessPlan;
use App\Models\CourseEnrollment;
use App\Models\CourseModule;
use App\Models\CourseSection;
use App\Models\FinancialAnomaly;
use App\Models\Lesson;
use App\Models\Order;
use App\Models\Package;
use App\Models\Setting;
use App\Models\User;
use App\Models\WalletDebitAllocation;
use App\Models\WalletTransaction;
use App\Services\CourseAccessPlanService;
use App\Services\CourseCheckoutService;
use App\Services\KashierOrderSettlementService;
use App\Services\FinancialAnomalyService;
use App\Services\FinancialProvenanceService;
use App\Services\WalletService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class CourseRewardContributionCapTest extends TestCase
{
    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->artisan('migrate:fresh', ['--force' => true])
            ->assertExitCode(0);
        $this->withoutMiddleware(WebsiteVisitorCount::class);

        // The disposable SQLite schema intentionally retains tenant columns
        // that the production MySQL cutover removes. Supply their legacy test
        // value without changing the production purchase contract.
        if (Schema::hasColumn('bills', 'tenant_id')) {
            Bill::creating(static fn (Bill $bill) => $bill->setAttribute('tenant_id', 1));
        }
        if (Schema::hasColumn('course_enrollments', 'tenant_id')) {
            CourseEnrollment::creating(
                static fn (CourseEnrollment $enrollment) => $enrollment->setAttribute('tenant_id', 1)
            );
        }

        Setting::query()->create([
            'site_name_ar' => 'Rokn',
            'max_reward_contribution_per_course' => 100,
            'max_course_promotion_percent' => 20,
            'reward_discount_percent' => 20, 'reward_coin_piastres' => 10,
        ]);
    }

    protected function tearDown(): void
    {
        DB::purge();
        parent::tearDown();
    }

    public function test_wallet_domain_cap_uses_course_debit_ledger_and_reward_refills_do_not_reset_it(): void
    {
        $user = $this->user();
        $course = $this->course(false);
        $wallet = app(WalletService::class);

        $this->creditPaid($user, 20);
        $this->creditReward($user, 40);
        $wallet->debit(
            (int) $user->id,
            40,
            'course_purchase',
            $this->key('base-debit'),
            $course,
            [],
            100
        );

        $this->creditReward($user, 40);
        $policy = $wallet->courseRewardContribution((int) $user->id, (int) $course->id, 100);
        self::assertSame(['cap' => 100, 'used' => 40, 'remaining' => 60], $policy);
        $wallet->debit(
            (int) $user->id,
            40,
            'course_full_track_upgrade',
            $this->key('guided-debit'),
            $course,
            [],
            $policy['remaining']
        );

        $this->creditReward($user, 40);
        $policy = $wallet->courseRewardContribution((int) $user->id, (int) $course->id, 100);
        self::assertSame(['cap' => 100, 'used' => 80, 'remaining' => 20], $policy);
        $finalDebit = $wallet->debit(
            (int) $user->id,
            40,
            'course_full_track_upgrade',
            $this->key('mentor-debit'),
            $course,
            [],
            $policy['remaining']
        );

        self::assertSame(20, (int) $finalDebit->reward_amount);
        self::assertSame(20, (int) $finalDebit->paid_amount);
        self::assertSame(
            ['cap' => 100, 'used' => 100, 'remaining' => 0],
            $wallet->courseRewardContribution((int) $user->id, (int) $course->id, 100)
        );
        self::assertSame(100, (int) WalletTransaction::query()
            ->where('user_id', $user->id)
            ->where('source_type', Course::class)
            ->where('source_id', $course->id)
            ->where('direction', WalletTransaction::DIRECTION_DEBIT)
            ->sum('reward_amount'));

        $fresh = $user->fresh();
        self::assertSame(20, (int) $fresh->wallet_coins);
        self::assertSame(0, (int) $fresh->wallet_purchased_coins);
        self::assertSame(20, (int) $fresh->wallet_reward_coins);
    }

    public function test_basic_redeems_rewards_and_a_later_upgrade_charges_the_cash_difference(): void
    {
        $user = $this->user();
        $course = $this->course(true);
        $this->plans($course);
        $this->creditPaid($user, 100);
        $this->creditReward($user, 40);
        $base = $this->capture($user, $course, 'basic');
        self::assertSame(40, (int) $base->reward_coins);
        self::assertSame('36.00', $base->final_amount);
        $this->creditReward($user, 40);
        $guided = $this->capture($user, $course, 'guided', 'upgrade');
        self::assertSame('40.00', $guided->final_amount);
        self::assertSame(0, (int) $guided->reward_coins);
        self::assertSame(100, (int) $user->fresh()->wallet_purchased_coins);
        self::assertSame(40, (int) $user->fresh()->wallet_reward_coins);
    }

    public function test_settled_course_payment_unlocks_ai_while_an_unfunded_wallet_enrollment_stays_isolated(): void
    {
        Queue::fake();
        $user = $this->user();
        $course = $this->course(true);
        $this->plans($course);
        CourseAccessPlan::query()->where('course_id', $course->id)->where('code', 'guided')
            ->update(['minimum_paid_coins' => 40]);
        CourseAccessPlan::query()->where('course_id', $course->id)->where('code', 'mentor')
            ->update(['minimum_paid_coins' => 190]);
        $this->creditPaid($user, 190);
        $this->creditReward($user, 500);

        $base = $this->capture($user, $course, 'basic');
        self::assertSame(80, (int) $base->reward_coins);
        $mentor = $this->capture($user, $course, 'mentor', 'upgrade');
        self::assertSame(0, (int) $mentor->paid_coins);
        self::assertTrue($this->allowsVariableCostFeatures($user, $course));
        $forgedUser = $this->user();
        $forgedOrder = Order::query()->create([
            'user_id' => $forgedUser->id,
            'course_id' => $course->id,
            'access_plan_id' => $course->accessPlans()->where('code', 'mentor')->value('id'),
            'access_plan_snapshot' => app(CourseAccessPlanService::class)->snapshot(
                $course->accessPlans()->where('code', 'mentor')->firstOrFail()
            ),
            'payment_method' => Order::PAYMENT_METHOD_WALLET_COINS,
            'amount' => 230,
            'final_amount' => 230,
            'total_coins' => 230,
            'paid_coins' => 0,
            'reward_coins' => 230,
            'status' => Order::STATUS_APPROVED,
            'financial_status' => Order::FINANCIAL_SETTLED,
            'approved_at' => now(),
        ]);
        $forgedEnrollment = CourseEnrollment::query()->create([
            'user_id' => $forgedUser->id,
            'course_id' => $course->id,
            'order_id' => $forgedOrder->id,
            'access_plan_order_id' => $forgedOrder->id,
            'access_plan_id' => $forgedOrder->access_plan_id,
            'access_plan_snapshot' => $forgedOrder->access_plan_snapshot,
            'is_active' => true,
            'enrolled_at' => now(),
        ]);

        self::assertFalse(app(FinancialAnomalyService::class)
            ->allowsVariableCostFeatures($forgedEnrollment));
        self::assertTrue(app(FinancialAnomalyService::class)
            ->allowsVariableCostFeatures(CourseEnrollment::query()
                ->where('user_id', $user->id)->where('course_id', $course->id)->firstOrFail()));
        self::assertSame(1, FinancialAnomaly::query()->where('status', 'open')->count());
        self::assertSame((int) $forgedUser->id, (int) FinancialAnomaly::query()->value('user_id'));
    }

    public function test_a_student_without_coins_can_open_a_full_price_checkout_without_a_wallet_debit(): void
    {
        $user = $this->user();
        $course = $this->course(true);
        $this->plans($course);
        $checkout = app(CourseCheckoutService::class);
        $quote = $checkout->create($user, ['course_id' => $course->id, 'access_plan_code' => 'basic', 'channel' => 'direct']);
        $pending = $checkout->authorize($user, $quote['id']);
        self::assertSame('pending_payment', $pending['status']);
        self::assertSame(4000, $quote['final_price']);
        self::assertSame(0, CourseEnrollment::query()->count());
        self::assertSame(0, WalletTransaction::query()->count());
    }

    public function test_purchase_returns_actionable_validation_when_dashboard_disables_every_plan(): void
    {
        $user = $this->user();
        $course = $this->course(true);
        $this->plans($course);
        $course->accessPlans()->update(['is_active' => false]);
        $this->creditPaid($user, 100);

        try {
            $this->capture($user, $course, 'basic');
            self::fail('An inactive course plan must not be sold.');
        } catch (ValidationException $error) {
            self::assertArrayHasKey('access_plan_code', $error->errors());
        }

        self::assertSame(0, Order::query()->where('course_id', $course->id)->count());
        self::assertSame(100, (int) $user->fresh()->wallet_coins);
    }

    public function test_stale_purchase_plan_never_reports_an_unperformed_upgrade_or_downgrade(): void
    {
        $user = $this->user();
        $course = $this->course(true);
        $this->plans($course);
        $service = app(CourseCheckoutService::class);
        $input = ['course_id' => $course->id, 'access_plan_code' => 'basic', 'channel' => 'direct'];
        $oldQuote = $service->create($user, $input);
        $paid = $this->capture($user, $course, 'mentor');
        self::assertSame('reconfirm_required', $service->authorize($user, $oldQuote['id'])['status']);
        self::assertSame('mentor', CourseEnrollment::where('user_id', $user->id)->sole()->access_plan_snapshot['code']);
        self::assertEquals($paid->id, Order::where('course_id', $course->id)->sole()->id);
    }

    private function capture(User $user, Course $course, string $plan, string $mode = 'purchase'): Order
    {
        $service = app(CourseCheckoutService::class);
        $quote = $service->create($user, ['course_id' => $course->id, 'access_plan_code' => $plan, 'mode' => $mode, 'channel' => 'direct']);
        $pending = $service->authorize($user, $quote['id']);
        $order = Order::byOrderRef($pending['payment']['order_ref'])->sole();

        return app(KashierOrderSettlementService::class)->fulfillOrder($order, 'capture-'.$order->id, [
            'merchantOrderId' => $order->order_ref, 'currency' => 'EGP', 'amount' => $order->final_amount,
        ]);
    }

    private function allowsVariableCostFeatures(User $user, Course $course): bool
    {
        return app(FinancialAnomalyService::class)->allowsVariableCostFeatures(
            CourseEnrollment::query()->where('user_id', $user->id)->where('course_id', $course->id)->firstOrFail()
        );
    }

    private function user(): User
    {
        return User::query()->forceCreate([
            'name' => 'Reward cap learner',
            'email' => 'reward-cap-'.(++$this->sequence).'@example.test',
            'phone' => '0100000'.str_pad((string) $this->sequence, 4, '0', STR_PAD_LEFT),
            'role' => 'client',
            'gender' => 'other',
            'active' => true,
            'wallet_coins' => 0,
            'wallet_purchased_coins' => 0,
            'wallet_reward_coins' => 0,
        ]);
    }

    private function course(bool $withSection): Course
    {
        $course = Course::query()->forceCreate([
            'tenant_id' => 1,
            'name_ar' => 'Reward cap course',
            'name_en' => 'Reward cap course',
            'description_ar' => 'Test course',
            'description_en' => 'Test course',
            'course_type' => 'online',
            'price' => 40,
            'is_main_course' => true,
            'is_coming_soon' => false,
            'is_catalog_visible' => true,
            'ai_chat_enabled' => true,
        ]);

        if ($withSection) {
            $module = CourseModule::query()->create([
                'course_id' => $course->id,
                'title_ar' => 'Test module',
                'order' => 1,
            ]);
            $lesson = Lesson::query()->create([
                'list_id' => $course->id,
                'title_ar' => 'Test reel',
                'duration_minutes' => 1,
            ]);
            CourseSection::query()->create([
                'course_id' => $course->id,
                'module_id' => $module->id,
                'title_ar' => 'Test section',
                'title_en' => 'Test section',
                'section_type' => 'lesson',
                'sectionable_type' => Lesson::class,
                'sectionable_id' => $lesson->id,
                'order' => 1,
            ]);
        }

        return $course;
    }

    private function plans(Course $course): void
    {
        foreach ([
            [
                'code' => 'basic', 'name_ar' => 'Basic', 'price_coins' => 40,
                'minimum_paid_coins' => 0,
                'chat_enabled' => false, 'chat_message_limit' => 0, 'chat_token_budget' => 0,
                'ai_budget_usd' => 0, 'request_reserve_usd' => 0,
                'project_feedback_token_budget' => 0,
                'project_feedback_budget_usd' => 0, 'project_feedback_reserve_usd' => 0,
                'project_followup_message_limit' => 0, 'project_followup_token_budget' => 0,
                'project_followup_budget_usd' => 0, 'project_followup_reserve_usd' => 0,
                'max_output_tokens' => 260, 'project_feedback_level' => 'pass_only',
                'project_output_enabled' => false, 'certificate_enabled' => true,
                'is_active' => true, 'sort_order' => 10,
            ],
            [
                'code' => 'guided', 'name_ar' => 'Guided', 'price_coins' => 80,
                'minimum_paid_coins' => 1,
                'chat_enabled' => true, 'chat_message_limit' => 25, 'chat_token_budget' => 12000,
                'ai_budget_usd' => 0.45, 'request_reserve_usd' => 0.015,
                'project_feedback_token_budget' => 6000,
                'project_feedback_budget_usd' => 0.20, 'project_feedback_reserve_usd' => 0.04,
                'project_followup_message_limit' => 0, 'project_followup_token_budget' => 0,
                'project_followup_budget_usd' => 0, 'project_followup_reserve_usd' => 0,
                'max_output_tokens' => 320, 'project_feedback_level' => 'report',
                'project_output_enabled' => false, 'certificate_enabled' => true,
                'is_active' => true, 'sort_order' => 20,
            ],
            [
                'code' => 'mentor', 'name_ar' => 'Mentor', 'price_coins' => 230,
                'minimum_paid_coins' => 1,
                'chat_enabled' => true, 'chat_message_limit' => 80, 'chat_token_budget' => 42000,
                'ai_budget_usd' => 1.50, 'request_reserve_usd' => 0.025,
                'project_feedback_token_budget' => 16000,
                'project_feedback_budget_usd' => 0.60, 'project_feedback_reserve_usd' => 0.08,
                'project_followup_message_limit' => 20, 'project_followup_token_budget' => 12000,
                'project_followup_budget_usd' => 0.30, 'project_followup_reserve_usd' => 0.025,
                'max_output_tokens' => 480, 'project_feedback_level' => 'enhanced',
                'project_output_enabled' => true, 'certificate_enabled' => true,
                'is_active' => true, 'sort_order' => 30,
            ],
        ] as $definition) {
            $course->accessPlans()->create($definition + ['price_egp' => $definition['price_coins']]);
        }
    }

    private function creditPaid(User $user, int $coins): void
    {
        $package = Package::query()->create([
            'name_ar' => 'Test package',
            'name_en' => 'Test package',
            'price' => $coins,
            'coins' => $coins,
        ]);
        $order = Order::query()->create([
            'user_id' => $user->id,
            'package_id' => $package->id,
            'package_coins' => $coins,
            'payment_method' => Order::PAYMENT_METHOD_KASHIER,
            'amount' => $coins,
            'discount_amount' => 0,
            'final_amount' => $coins,
            'status' => Order::STATUS_APPROVED,
            'financial_status' => Order::FINANCIAL_SETTLED,
            'approved_at' => now(),
        ]);
        $credit = app(WalletService::class)->credit(
            (int) $user->id,
            $coins,
            'package_purchase',
            $this->key('paid-credit'),
            $order,
            ['package_id' => (int) $package->id],
            WalletTransaction::BUCKET_PAID
        );
        app(FinancialProvenanceService::class)->recordPaidPackageCredit($order, $credit);
    }

    private function creditReward(User $user, int $coins): void
    {
        app(WalletService::class)->credit(
            (int) $user->id,
            $coins,
            'test_reward_refill',
            $this->key('reward-credit'),
            null,
            [],
            WalletTransaction::BUCKET_REWARD
        );
    }

    private function key(string $operation): string
    {
        return sprintf('test:%s:%04d', $operation, ++$this->sequence);
    }
}
