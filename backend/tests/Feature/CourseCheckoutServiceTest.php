<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\StorePurchaseProviderGateway;
use App\Data\VerifiedStorePurchase;
use App\Events\CourseCompleted;
use App\Exceptions\CourseCheckoutRejected;
use App\Exceptions\KashierCheckoutConflict;
use App\Http\Middleware\AppFrontNameSpace;
use App\Http\Middleware\WebsiteVisitorCount;
use App\Listeners\AwardLevelBadge;
use App\Models\AdminNotification;
use App\Models\AiEntitlementUsage;
use App\Models\AiUsageEvent;
use App\Models\Bill;
use App\Models\CoinEarningMethod;
use App\Models\Coupon;
use App\Models\Course;
use App\Models\CourseCheckout;
use App\Models\CourseEnrollment;
use App\Models\CourseModule;
use App\Models\CourseSection;
use App\Models\Lesson;
use App\Models\Level;
use App\Models\Order;
use App\Models\OutboxEvent;
use App\Models\Package;
use App\Models\ProductEvent;
use App\Models\Setting;
use App\Models\StorePurchase;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\AdminCourseLifecycleService;
use App\Services\CourseCheckoutService;
use App\Services\CourseEnrollmentWriter;
use App\Services\CourseEntitlementService;
use App\Services\CoursePlanUpgradeAction;
use App\Services\CoursePlanUpgradeEligibilityService;
use App\Services\CoursePurchaseAction;
use App\Services\FinancialProvenanceService;
use App\Services\KashierCheckoutOrderService;
use App\Services\KashierOrderSettlementService;
use App\Services\OrderLifecycleService;
use App\Services\PackageChannelPricingService;
use App\Services\ProductEventService;
use App\Services\StoreBillingAccountIdentity;
use App\Services\WalletService;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class CourseCheckoutServiceTest extends TestCase
{
    use RefreshDatabase;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        CarbonImmutable::setTestNow('2026-09-15T12:00:00Z');
        if (Schema::hasColumn('bills', 'tenant_id')) {
            Bill::creating(static fn (Bill $row) => $row->setAttribute('tenant_id', 1));
        }
        if (Schema::hasColumn('course_enrollments', 'tenant_id')) {
            CourseEnrollment::creating(static fn (CourseEnrollment $row) => $row->setAttribute('tenant_id', 1));
        }
        Setting::query()->create(['site_name_ar' => 'Rokn', 'max_course_promotion_percent' => 20]);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public static function walletPurchaseDecisions(): iterable
    {
        foreach (['authorize', 'cancel'] as $first) {
            foreach (['authorize', 'cancel'] as $next) {
                yield "$first then $next" => [$first, $next];
            }
        }
    }

    #[DataProvider('walletPurchaseDecisions')]
    public function test_wallet_checkout_keeps_the_first_committed_decision_when_requests_resume(string $first, string $next): void
    {
        [$user, $course] = $this->fixture(500, 200);
        $quote = $this->actingAs($user, 'api')->postJson('/api/v1/course-checkouts', $this->input($course))
            ->assertOk()->json('data.id');
        $uri = '/api/v1/course-checkouts/'.$quote;
        $state = 'quoted';
        foreach ([[$next, true], [$first, false], ['resume', false], [$next, false]] as [$action, $frozen]) {
            config(['operations.disaster_recovery_mode' => $frozen]);
            $response = $this->postJson($uri.'/'.$action);
            if ($frozen) {
                $response->assertServiceUnavailable();
            } else {
                if ($state === 'quoted') {
                    $state = $action === 'authorize' ? 'completed' : 'cancelled';
                }
                $response->assertOk()->assertJsonPath('data.status', $state);
            }
            $receipt = $this->getJson($uri)->assertOk()->assertJsonPath('data.status', $state);
            $purchased = $state === 'completed';
            if ($purchased) {
                $orderId = (int) Order::query()->where('course_id', $course->id)->sole()->id;
                $receipt->assertJsonPath('data.purchase.order_id', $orderId);
                $this->getJson('/api/v1/course-checkouts?course_id='.$course->id)->assertOk()
                    ->assertJsonPath('data.id', $quote)->assertJsonPath('data.purchase.access_active', true);
            }
            self::assertSame((int) $purchased, CourseEnrollment::query()->where('course_id', $course->id)->count());
            self::assertSame((int) $purchased, Order::query()->where('course_id', $course->id)->count());
            $wallet = $user->fresh();
            self::assertSame($purchased ? 180 : 500, (int) $wallet->wallet_purchased_coins);
            self::assertSame($purchased ? 120 : 200, (int) $wallet->wallet_reward_coins);
        }
    }

    public function test_read_only_status_does_not_authorize_or_spend(): void
    {
        [$user, $course, $service] = $this->fixture(500, 200);
        $quote = $service->create($user, $this->input($course));
        self::assertSame('quoted', $quote['status']);
        self::assertSame(80, $quote['allocation']['reward_coins']);
        self::assertSame(320, $quote['allocation']['paid_coins']);
        self::assertSame('quoted', $service->show($user, $quote['id'])['status']);
        self::assertSame(0, CourseEnrollment::query()->count());
        self::assertSame(700, (int) $user->fresh()->wallet_coins);
        self::assertSame(['checkout_quoted'], ProductEvent::query()->pluck('event_name')->all());
        self::assertSame('server', ProductEvent::query()->sole()->source);
        self::assertNull(ProductEvent::query()->sole()->session_key);
    }

    public function test_purchase_exit_offer_uses_checkout_math_without_creating_a_checkout_or_spending(): void
    {
        [$user, $course] = $this->fixture(0, 20);
        $task = $this->exitTask(50);
        $before = [CourseCheckout::count(), Order::count(), WalletTransaction::count(), CourseEnrollment::count()];
        $this->exitOffer($user, $course)->assertOk()
            ->assertJsonPath('data.task_id', (string) $task->id)
            ->assertJsonPath('data.link', '/wallet')
            ->assertJsonPath('data.purchase_exit.course_id', (string) $course->id)
            ->assertJsonPath('data.purchase_exit.access_plan_code', 'basic')
            ->assertJsonPath('data.purchase_exit.additional_discount_coins', 50);
        self::assertSame($before, [CourseCheckout::count(), Order::count(), WalletTransaction::count(), CourseEnrollment::count()]);
        self::assertSame(20, (int) $user->fresh()->wallet_reward_coins);
    }

    public function test_exit_offer_caps_the_benefit_at_the_shortfall_not_the_full_task_amount(): void
    {
        [$user, $course] = $this->fixture(380, 0);
        $this->exitTask(50);
        $this->exitOffer($user, $course)->assertOk()
            ->assertJsonPath('data.purchase_exit.additional_discount_coins', 20);
    }

    public function test_exit_offer_requires_full_task_credit_room_and_skips_large_candidates(): void
    {
        [$user, $course] = $this->fixture(0, 20);
        Setting::query()->firstOrFail()->update(['reward_balance_cap' => 30]);
        $this->exitTask(50);
        $this->exitOffer($user, $course)->assertOk()->assertJsonPath('data', null);
        $smaller = CoinEarningMethod::query()->create([
            'title_ar' => 'تابعنا على إنستجرام', 'title_en' => 'Follow us on Instagram', 'coins_amount' => 10,
            'action_key' => 'instagram_exit_small', 'requires_external_visit' => true,
            'action_url' => 'https://instagram.com/rokn', 'is_active' => true, 'sort_order' => 2,
        ]);
        $this->exitOffer($user, $course)->assertOk()
            ->assertJsonPath('data.task_id', (string) $smaller->id)
            ->assertJsonPath('data.purchase_exit.additional_discount_coins', 10);
    }

    public function test_exit_offer_omits_saturated_or_wallet_funded_purchases_and_paid_floors(): void
    {
        $this->exitTask(50);
        foreach ([[0, 80], [400, 0], [0, 0]] as [$paid, $reward]) {
            [$user, $course] = $this->fixture($paid, $reward);
            if ($paid === 0 && $reward === 0) {
                $course->accessPlans()->where('code', 'basic')->update(['minimum_paid_coins' => 400]);
            }
            $this->exitOffer($user, $course)->assertOk()->assertJsonPath('data', null);
        }
    }

    public function test_exit_offer_omits_claimed_tasks_inactive_templates_and_pending_payments(): void
    {
        [$user, $course, $service] = $this->fixture(0, 0);
        $task = $this->exitTask(50);
        $user->coinEarnings()->create(['coin_earning_method_id' => $task->id, 'amount' => 50]);
        $this->exitOffer($user, $course)->assertOk()->assertJsonPath('data', null);
        // Another learner has not consumed the task but a pending payment
        // still owns their journey, even on a different course.
        $other = $this->user();
        $otherCourse = $this->course(true);
        $this->plans($otherCourse);
        $checkout = $service->create($other, $this->input($otherCourse));
        CourseCheckout::query()->where('public_id', $checkout['id'])->firstOrFail()
            ->update(['status' => 'pending_payment']);
        $this->exitOffer($other, $course)->assertOk()->assertJsonPath('data', null);
        AdminNotification::query()->where('system_key', 'coin_offer')->update(['is_active' => false]);
        $this->exitOffer($this->user(), $course)->assertOk()->assertJsonPath('data', null);
    }

    public function test_exit_offer_rejects_partial_context_and_omits_existing_ownership(): void
    {
        [$user, $course, $service] = $this->fixture(500, 0);
        $this->exitTask(50);
        $quote = $service->create($user, $this->input($course));
        $service->authorize($user, $quote['id']);
        $this->exitOffer($user, $course)->assertOk()->assertJsonPath('data', null);
        $this->withToken($user->generateApiToken())->getJson('/api/v1/engagement/next?course_id='.$course->id)
            ->assertUnprocessable();
    }

    private function exitTask(int $amount): CoinEarningMethod
    {
        CoinEarningMethod::query()->update(['is_active' => false]);

        return CoinEarningMethod::query()->create([
            'title_ar' => 'تابعنا على إنستجرام', 'title_en' => 'Follow us on Instagram', 'coins_amount' => $amount,
            'action_key' => 'instagram_exit', 'requires_external_visit' => true,
            'action_url' => 'https://instagram.com/rokn', 'is_active' => true, 'sort_order' => 1,
        ]);
    }

    public function test_course_exit_offer_respects_offers_opt_out_without_requiring_os_push_permission(): void
    {
        [$user, $course] = $this->fixture(0, 0);
        $this->exitTask(50);
        $user->forceFill(['marketing_notifications_enabled' => false])->save();
        $this->exitOffer($user, $course)->assertOk()->assertJsonPath('data', null);
        $user->forceFill(['marketing_notifications_enabled' => true, 'notifications_status' => false])->save();
        $this->exitOffer($user, $course)->assertOk()->assertJsonPath('data.purchase_exit.additional_discount_coins', 50);
        self::assertSame(0, CourseCheckout::query()->count());
    }

    private function exitOffer(User $user, Course $course): TestResponse
    {
        $this->withoutMiddleware([AppFrontNameSpace::class, WebsiteVisitorCount::class]);
        // Feature requests share a container; the real bearer guard caches
        // its authenticated model/request. Start a fresh HTTP auth owner so
        // a prior learner or opt-out cannot mask this request's actual token.
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->generateApiToken())->getJson('/api/v1/engagement/next?'.http_build_query([
            'course_id' => $course->id, 'access_plan_code' => 'basic',
        ]));
    }

    public function test_default_upgrade_skips_an_unfundable_middle_plan_without_spending(): void
    {
        [$user, $course, $service] = $this->fixture(2000, 500);
        $this->withoutMiddleware(WebsiteVisitorCount::class);
        $base = $service->create($user, $this->input($course));
        $service->authorize($user, $base['id']);
        // Basic captured 400 coins, paid contribution 320. Guided's remaining
        // paid floor is 180, more than its 100-coin price difference.
        $course->accessPlans()->where('code', 'guided')->update(['price_coins' => 500, 'minimum_paid_coins' => 500]);
        $before = [(int) $user->fresh()->wallet_coins, WalletTransaction::query()->count(), Order::query()->count()];
        $this->actingAs($user, 'api')->getJson('/api/v1/courses/'.$course->id.'/full-track-upgrade')
            ->assertOk()->assertJsonPath('data.upgrade_available', true)
            ->assertJsonPath('data.available_plan_codes', ['mentor'])
            ->assertJsonPath('data.target_plan_code', 'mentor');
        self::assertSame($before, [(int) $user->fresh()->wallet_coins, WalletTransaction::query()->count(), Order::query()->count()]);
    }

    public function test_chat_upgrade_depends_on_messages_and_spend_even_after_the_token_estimate_is_exceeded(): void
    {
        [$user, $course, $service] = $this->fixture(2000, 500);
        $this->withoutMiddleware(WebsiteVisitorCount::class);
        $base = $service->create($user, $this->input($course));
        $service->authorize($user, $base['id']);
        $enrollment = CourseEnrollment::query()->where('user_id', $user->id)->firstOrFail();
        $course->accessPlans()->where('code', 'guided')->update(['is_active' => false]);
        AiEntitlementUsage::query()->create([
            'enrollment_id' => $enrollment->id, 'feature' => 'course_chat',
            'used_requests' => 1, 'reserved_requests' => 0,
            'used_tokens' => 50000, 'reserved_tokens' => 0,
            'used_cost_usd' => 0, 'reserved_cost_usd' => 0,
        ]);
        $events = AiUsageEvent::query()->count();
        $this->actingAs($user, 'api')->getJson('/api/v1/courses/'.$course->id.'/full-track-upgrade?required_feature=chat')
            ->assertOk()->assertJsonPath('data.upgrade_available', true)
            ->assertJsonPath('data.available_plan_codes', ['mentor']);
        self::assertSame($events, AiUsageEvent::query()->count());
        self::assertSame(0, (int) $enrollment->aiUsages()->firstOrFail()->reserved_requests);
    }

    public function test_exhausted_guided_chat_can_offer_mentor_but_never_renews_the_highest_plan(): void
    {
        [$user, $course, $service] = $this->fixture(2000, 500);
        $this->withoutMiddleware(WebsiteVisitorCount::class);
        $guided = $service->create($user, array_replace($this->input($course), ['access_plan_code' => 'guided']));
        $service->authorize($user, $guided['id']);
        $enrollment = CourseEnrollment::query()->where('user_id', $user->id)->firstOrFail();
        $usage = AiEntitlementUsage::query()->create([
            'enrollment_id' => $enrollment->id, 'feature' => 'course_chat',
            'used_requests' => 25, 'reserved_requests' => 0,
            'used_tokens' => 1000, 'reserved_tokens' => 0, 'used_cost_usd' => '0.100000', 'reserved_cost_usd' => 0,
        ]);
        $this->actingAs($user, 'api')->getJson('/api/v1/courses/'.$course->id.'/full-track-upgrade?required_feature=chat')
            ->assertOk()->assertJsonPath('data.upgrade_available', true)
            ->assertJsonPath('data.available_plan_codes', ['mentor']);
        $rewardBalance = (int) $user->fresh()->wallet_reward_coins;
        $upgrade = $service->create($user, ['course_id' => $course->id, 'access_plan_code' => 'mentor',
            'mode' => 'upgrade', 'channel' => 'google', 'required_feature' => 'chat']);
        self::assertSame(['paid_coins' => 250, 'reward_coins' => 0], $upgrade['allocation']);
        self::assertSame('completed', $service->authorize($user, $upgrade['id'])['status']);
        self::assertSame($rewardBalance, (int) $user->fresh()->wallet_reward_coins);
        self::assertSame(25, (int) $usage->fresh()->used_requests);
        $this->getJson('/api/v1/courses/'.$course->id.'/full-track-upgrade?required_feature=chat')
            ->assertOk()->assertJsonPath('data.upgrade_available', false)
            ->assertJsonPath('data.available_plan_codes', []);
    }

    public function test_project_discussion_offer_preserves_usage_from_an_older_larger_allowance(): void
    {
        [$user, $course, $service] = $this->fixture(2000, 500);
        $this->withoutMiddleware(WebsiteVisitorCount::class);
        $course->accessPlans()->where('code', 'guided')->update([
            'project_feedback_level' => 'enhanced', 'project_followup_message_limit' => 30,
            'project_followup_token_budget' => 12000, 'project_followup_budget_usd' => .30,
            'project_followup_reserve_usd' => .025,
        ]);
        $guided = $service->create($user, array_replace($this->input($course), ['access_plan_code' => 'guided']));
        $service->authorize($user, $guided['id']);
        $enrollment = CourseEnrollment::query()->where('user_id', $user->id)->firstOrFail();
        AiEntitlementUsage::query()->create([
            'enrollment_id' => $enrollment->id, 'feature' => 'project_followup',
            'used_requests' => 20, 'reserved_requests' => 0,
            'used_tokens' => 1000, 'reserved_tokens' => 0, 'used_cost_usd' => .10, 'reserved_cost_usd' => 0,
        ]);
        $this->actingAs($user, 'api')->getJson('/api/v1/courses/'.$course->id.'/full-track-upgrade?required_feature=project_discussion')
            ->assertOk()->assertJsonPath('data.upgrade_available', false)
            ->assertJsonPath('data.available_plan_codes', []);
    }

    public function test_captured_chat_revision_changes_on_purchase_not_catalogue_edits(): void
    {
        [$user, $course, $service] = $this->fixture(2000, 500);
        $this->withoutMiddleware(WebsiteVisitorCount::class);
        $guided = $service->create($user, array_replace($this->input($course), ['access_plan_code' => 'guided']));
        $service->authorize($user, $guided['id']);
        $this->actingAs($user, 'api');
        $url = '/api/v1/courses/'.$course->id.'/details';
        $first = $this->getJson($url)->assertOk()->json('data.chat_entitlement_revision');
        self::assertIsString($first);
        $course->accessPlans()->where('code', 'guided')->update(['chat_message_limit' => 10]);
        self::assertSame($first, $this->getJson($url)->assertOk()->json('data.chat_entitlement_revision'));
        $upgrade = $service->create($user, ['course_id' => $course->id, 'access_plan_code' => 'mentor',
            'mode' => 'upgrade', 'channel' => 'google', 'required_feature' => 'chat']);
        $service->authorize($user, $upgrade['id']);
        self::assertNotSame($first, $this->getJson($url)->assertOk()->json('data.chat_entitlement_revision'));
    }

    public function test_snapshotless_grant_reads_do_not_use_mutable_paid_plan_terms(): void
    {
        [$user, $course] = $this->fixture(2000, 500);
        $grant = new CourseEnrollment([
            'user_id' => $user->id, 'course_id' => $course->id,
            'is_active' => true, 'access_plan_id' => null, 'access_plan_snapshot' => null,
        ]);
        $grant->setRelation('order', null);
        $offers = app(CoursePlanUpgradeEligibilityService::class);
        self::assertSame('guided', $offers->targetPlan($course, $grant)?->code);
        // A paid legacy record with no valid receipt is not reconstructed from
        // whichever plan the catalogue happens to contain today.
        $grant->setRelation('order', new Order(['payment_method' => Order::PAYMENT_METHOD_WALLET_COINS]));
        self::assertNull($offers->targetPlan($course, $grant));
        self::assertSame([], $offers->availablePlans($course, $grant, 'chat')->all());
    }

    public function test_chat_intent_rejects_a_projects_only_upgrade_without_spending(): void
    {
        [$user, $course, $service] = $this->fixture(2000, 500);
        $this->withoutMiddleware(WebsiteVisitorCount::class);
        $base = $service->create($user, $this->input($course));
        $service->authorize($user, $base['id']);
        $before = (int) $user->fresh()->wallet_coins;
        $course->accessPlans()->where('code', 'guided')->update(['chat_enabled' => false]);
        $this->actingAs($user, 'api')->postJson('/api/v1/course-checkouts', [
            'course_id' => $course->id, 'access_plan_code' => 'guided', 'mode' => 'upgrade',
            'channel' => 'google', 'required_feature' => 'chat',
        ])->assertStatus(409)->assertJsonPath('code', 'checkout_feature_unavailable');
        self::assertSame($before, (int) $user->fresh()->wallet_coins);
        self::assertSame('basic', CourseEnrollment::query()->where('user_id', $user->id)->firstOrFail()->access_plan_snapshot['code']);
        $valid = $service->create($user, ['course_id' => $course->id, 'access_plan_code' => 'mentor',
            'mode' => 'upgrade', 'channel' => 'google', 'required_feature' => 'chat']);
        self::assertSame('chat', $valid['required_feature']);
        self::assertSame('completed', $service->authorize($user, $valid['id'])['status']);
    }

    public function test_certificate_upgrade_only_offers_eligible_plans_and_rechecks_before_charging(): void
    {
        [$user, $course, $service] = $this->fixture(2000, 500);
        $this->withoutMiddleware(WebsiteVisitorCount::class);
        $base = $service->create($user, $this->input($course));
        $service->authorize($user, $base['id']);
        $course->accessPlans()->where('code', 'guided')->update(['certificate_enabled' => false]);
        $course->accessPlans()->where('code', 'mentor')->update(['certificate_enabled' => true]);
        $this->actingAs($user, 'api')->getJson('/api/v1/courses/'.$course->id.'/full-track-upgrade?required_feature=certificate')
            ->assertOk()->assertJsonPath('data.available_plan_codes', ['mentor']);
        $input = ['course_id' => $course->id, 'mode' => 'upgrade', 'channel' => 'google', 'required_feature' => 'certificate'];
        $this->postJson('/api/v1/course-checkouts', $input + ['access_plan_code' => 'guided'])
            ->assertStatus(409)->assertJsonPath('code', 'checkout_feature_unavailable');
        $quote = $service->create($user, $input + ['access_plan_code' => 'mentor']);
        $balance = $user->fresh()->wallet_coins;
        $course->accessPlans()->where('code', 'mentor')->update(['certificate_enabled' => false]);
        self::assertSame('reconfirm_required', $service->authorize($user, $quote['id'])['status']);
        self::assertSame($balance, $user->fresh()->wallet_coins);
    }

    public function test_required_feature_is_rechecked_before_authorization(): void
    {
        [$user, $course, $service] = $this->fixture(2000, 500);
        $base = $service->create($user, $this->input($course));
        $service->authorize($user, $base['id']);
        $quote = $service->create($user, ['course_id' => $course->id, 'access_plan_code' => 'guided',
            'mode' => 'upgrade', 'channel' => 'google', 'required_feature' => 'chat']);
        $before = (int) $user->fresh()->wallet_coins;
        $course->accessPlans()->where('code', 'guided')->update(['chat_enabled' => false]);
        self::assertSame('reconfirm_required', $service->authorize($user, $quote['id'])['status']);
        self::assertSame($before, (int) $user->fresh()->wallet_coins);
    }

    public function test_authorization_and_resume_are_idempotent_and_use_existing_ledger(): void
    {
        [$user, $course, $service] = $this->fixture(500, 200);
        $quote = $service->create($user, $this->input($course));
        $first = $service->authorize($user, $quote['id']);
        self::assertSame('completed', $first['status'], json_encode($first));
        $again = $service->resume($user, $quote['id']);
        self::assertSame($first['purchase']['order_id'], $again['purchase']['order_id']);
        self::assertSame(1, Order::query()->where('course_id', $course->id)->count());
        self::assertSame(180, (int) $user->fresh()->wallet_purchased_coins);
        self::assertSame(120, (int) $user->fresh()->wallet_reward_coins);
    }

    public function test_latest_receipt_confirms_only_a_current_financially_effective_enrollment(): void
    {
        [$user, $course, $service] = $this->fixture(500, 200);
        $quote = $service->create($user, array_replace($this->input($course), ['channel' => 'direct']));
        $completed = $service->authorize($user, $quote['id']);
        self::assertSame('completed', $completed['status']);
        $order = Order::query()->findOrFail($completed['purchase']['order_id']);
        $enrollment = CourseEnrollment::query()->where('course_id', $course->id)->sole();

        $this->actingAs($user, 'api');
        $url = '/api/v1/course-checkouts?course_id='.$course->id;
        $ledgerCount = WalletTransaction::query()->count();
        $this->getJson($url)->assertOk()
            ->assertJsonPath('data.id', $quote['id'])
            ->assertJsonPath('data.purchase.access_active', true);
        self::assertSame($ledgerCount, WalletTransaction::query()->count());

        $enrollment->forceFill(['expires_at' => now()->subMinute()])->save();
        $this->getJson($url)->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.purchase.access_active', false);

        $enrollment->forceFill(['expires_at' => null])->save();
        app(OrderLifecycleService::class)->registerReversal(
            $order, Order::FINANCIAL_REFUNDED, 'Verified refund', 'checkout-reopen-refund'
        );
        $this->getJson($url)->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.purchase.access_active', false);
    }

    public function test_selected_topup_keeps_the_quoted_reward_discount_and_surplus(): void
    {
        [$user, $course, $service] = $this->fixture(0, 200);
        $package = $this->storePackage(350);
        $quote = $service->create($user, $this->input($course) + ['package_id' => $package->id]);
        self::assertSame(320, $quote['deficit']);
        self::assertSame(['paid_coins' => 320, 'reward_coins' => 80], $quote['allocation']);
        self::assertSame(120, $quote['remaining_reward_balance']);
        self::assertSame(30, $quote['remaining_purchased_balance']);
        self::assertSame('pending_payment', $service->authorize($user, $quote['id'])['status']);
        self::assertSame(0, CourseEnrollment::query()->count());
        $receipt = $this->fund($user, $package);
        $complete = $service->bindStorePurchase($user, $quote['id'], $receipt);
        self::assertSame('completed', $complete['status'], json_encode($complete));
        self::assertSame(120, (int) $user->fresh()->wallet_reward_coins);
        self::assertSame(30, (int) $user->fresh()->wallet_purchased_coins);
        self::assertSame('completed', $service->bindStorePurchase($user, $quote['id'], $receipt)['status']);
        self::assertSame(1, CourseEnrollment::query()->count());
    }

    public function test_large_native_package_does_not_remove_the_reward_discount(): void
    {
        [$user, $course, $service] = $this->fixture(0, 200);
        $package = $this->storePackage(900);
        $quote = $service->create($user, $this->input($course) + ['package_id' => $package->id]);
        self::assertSame(80, $quote['allocation']['reward_coins']);
        self::assertSame(320, $quote['allocation']['paid_coins']);
        self::assertSame(320, $quote['deficit']);
        self::assertSame(580, $quote['remaining_purchased_balance']);
    }

    public function test_unbound_quote_keeps_all_reward_eligible_packages_for_native_price_selection(): void
    {
        [$user, $course, $service] = $this->fixture(0, 200);
        $small = $this->storePackage(320);
        $large = $this->storePackage(900);
        // Catalogue price order need not match the native store's localized
        // prices. Do not preselect the large package and hide the small one.
        $large->forceFill(['price' => 50])->save();
        $quote = $service->create($user, $this->input($course));
        self::assertNull($quote['selected_package']);
        self::assertSame(['paid_coins' => 320, 'reward_coins' => 80], $quote['allocation']);
        self::assertSame(320, $quote['deficit']);
        self::assertSame([(int) $large->id, (int) $small->id], array_column($quote['recommended_packages'], 'id'));
        try {
            $service->authorize($user, $quote['id']);
            self::fail('A native funding package must be bound before authorization');
        } catch (\DomainException $exception) {
            self::assertSame('checkout_package_required', $exception->getMessage());
        }
        self::assertSame('quoted', $service->show($user, $quote['id'])['status']);
        self::assertSame(200, (int) $user->fresh()->wallet_reward_coins);
        self::assertSame(0, CourseEnrollment::query()->count());

        $bound = $service->create($user, $this->input($course) + ['package_id' => $small->id]);
        self::assertSame(320, $bound['deficit']);
        self::assertSame(80, $bound['allocation']['reward_coins']);
        self::assertSame('pending_payment', $service->authorize($user, $bound['id'])['status']);
    }

    public function test_http_reviewer_wallet_quote_has_consistent_deficit_before_and_after_package_binding(): void
    {
        [$user, $course] = $this->fixture(20, 30);
        $this->withoutMiddleware(WebsiteVisitorCount::class);
        $package = $this->storePackage(900);
        foreach (['basic' => 400, 'guided' => 650] as $code => $price) {
            $input = array_replace($this->input($course), ['access_plan_code' => $code]);
            $unbound = $this->actingAs($user, 'api')->postJson('/api/v1/course-checkouts', $input)->assertOk()->json('data');
            self::assertNull($unbound['selected_package']);
            self::assertSame($price - 50, $unbound['deficit']);
            self::assertSame(30, $unbound['allocation']['reward_coins']);

            $bound = $this->postJson('/api/v1/course-checkouts', $input + ['package_id' => $package->id])->assertOk()->json('data');
            self::assertSame(30, $bound['allocation']['reward_coins']);
            self::assertSame($price - 30, $bound['allocation']['paid_coins']);
            self::assertSame($price - 50, $bound['deficit']);
            self::assertSame(950 - $price, $bound['remaining_purchased_balance']);
            self::assertSame(0, $bound['remaining_reward_balance']);
            foreach ([$unbound, $bound] as $snapshot) {
                self::assertSame($snapshot['final_price'], array_sum($snapshot['allocation']));
                self::assertSame(max(0, $snapshot['allocation']['paid_coins'] - $snapshot['purchased_balance']), $snapshot['deficit']);
                self::assertSame($snapshot['final_price'] + $snapshot['discount_amount'], $snapshot['original_price']);
            }
            $this->getJson('/api/v1/course-checkouts/'.$bound['id'])->assertOk()
                ->assertJsonPath('data.deficit', $price - 50);
        }
        self::assertSame(20, (int) $user->fresh()->wallet_purchased_coins);
        self::assertSame(30, (int) $user->fresh()->wallet_reward_coins);
        self::assertSame(0, CourseEnrollment::query()->count());
    }

    public function test_cancelled_or_expired_authorization_never_auto_spends_late_funding(): void
    {
        foreach (['cancelled', 'expired'] as $state) {
            [$user, $course, $service] = $this->fixture(0, 200);
            $package = $this->storePackage(350);
            $quote = $service->create($user, $this->input($course) + ['package_id' => $package->id]);
            $service->authorize($user, $quote['id']);
            if ($state === 'cancelled') {
                $service->cancel($user, $quote['id']);
            } else {
                $this->travel(16)->minutes();
            }
            $receipt = $this->fund($user, $package);
            self::assertSame($state, $service->bindStorePurchase($user, $quote['id'], $receipt)['status']);
            self::assertSame(350, (int) $user->fresh()->wallet_purchased_coins);
            self::assertFalse(CourseEnrollment::query()->where('user_id', $user->id)->exists());
            $this->travelBack();
        }
    }

    public static function delayedStoreReceiptStates(): array
    {
        $cases = [];
        foreach (['google', 'apple'] as $provider) {
            foreach (['pending', 'expired', 'cancelled', 'expired_then_cancelled', 'new_consent', 'changed_terms', 'paid_late'] as $state) {
                $cases[$provider.' '.$state] = [$provider, $state];
            }
        }

        return $cases;
    }

    #[DataProvider('delayedStoreReceiptStates')]
    public function test_receipt_delivery_time_does_not_replace_verified_purchase_time(string $provider, string $state): void
    {
        [$user, $course, $service] = $this->fixture(0, 200);
        $package = $this->storePackage(350);
        $package->forceFill(['apple_enabled' => true, 'apple_product_id' => 'rokn.test.apple'])->save();
        $input = array_replace($this->input($course), ['channel' => $provider, 'package_id' => $package->id]);
        $quote = $service->create($user, $input);
        $service->authorize($user, $quote['id']);
        $this->travel(1)->minutes();
        $purchasedAt = now()->toImmutable();
        if ($state === 'cancelled') {
            $service->cancel($user, $quote['id']);
        }
        $this->travel(20)->minutes();
        if (in_array($state, ['expired', 'expired_then_cancelled'], true)) {
            self::assertSame('expired', $service->resume($user, $quote['id'])['status']);
        }
        if ($state === 'expired_then_cancelled') {
            self::assertSame('cancelled', $service->cancel($user, $quote['id'])['status']);
        }
        if ($state === 'new_consent') {
            $newQuote = $service->create($user, $input);
            $service->authorize($user, $newQuote['id']);
        }
        if ($state === 'changed_terms') {
            $course->forceFill(['authoring_version' => 2, 'last_published_authoring_version' => 2])->save();
        }
        if ($state === 'paid_late') {
            $purchasedAt = now()->toImmutable();
        }
        $receipt = $this->fund($user, $package, $provider);
        $receipt->forceFill(['provider' => $provider, 'provider_payload' => ['checkout_profile_id' => $quote['id']]
            + ($provider === 'apple' ? ['purchase_date' => $purchasedAt->getTimestampMs()]
                : ['purchase_completed_at' => $purchasedAt->toIso8601String()])])->save();
        $expected = match ($state) {
            'cancelled', 'expired_then_cancelled' => 'cancelled',
            'new_consent', 'changed_terms' => 'reconfirm_required',
            'paid_late' => 'expired',
            default => 'completed',
        };
        self::assertSame($expected, $service->bindStorePurchase($user, $quote['id'], $receipt)['status']);
        self::assertSame($expected, $service->bindStorePurchase($user, $quote['id'], $receipt)['status']);
        self::assertSame($expected === 'completed' ? 30 : 350, (int) $user->fresh()->wallet_purchased_coins);
        self::assertSame($expected === 'completed' ? 1 : 0, CourseEnrollment::query()->where('user_id', $user->id)->count());
    }

    public function test_price_revision_change_after_payment_requires_new_consent(): void
    {
        [$user, $course, $service] = $this->fixture(0, 200);
        $package = $this->storePackage(350);
        $quote = $service->create($user, $this->input($course) + ['package_id' => $package->id]);
        $service->authorize($user, $quote['id']);
        $course->forceFill(['authoring_version' => 2, 'last_published_authoring_version' => 2])->save();
        $receipt = $this->fund($user, $package);
        self::assertSame('reconfirm_required', $service->bindStorePurchase($user, $quote['id'], $receipt)['status']);
        self::assertSame(350, (int) $user->fresh()->wallet_purchased_coins);
        self::assertSame(0, CourseEnrollment::query()->count());
    }

    public function test_stale_store_receipt_is_credit_only_not_new_checkout_authorization(): void
    {
        [$user, $course, $service] = $this->fixture(0, 200);
        $package = $this->storePackage(350);
        $quote = $service->create($user, $this->input($course) + ['package_id' => $package->id]);
        $service->authorize($user, $quote['id']);
        $receipt = $this->fund($user, $package);
        $receipt->forceFill(['provider_payload' => ['purchase_completed_at' => now()->subHour()->toIso8601String()]])->save();
        $result = $service->bindStorePurchase($user, $quote['id'], $receipt);
        self::assertSame('checkout_receipt_not_bound', $result['error_code']);
        self::assertSame(0, CourseEnrollment::query()->count());
    }

    public static function unboundStoreReceiptTimes(): array
    {
        return [
            'google one second earlier' => ['google', true],
            'google missing time' => ['google', false],
            'apple one second earlier' => ['apple', true],
            'apple missing time' => ['apple', false],
        ];
    }

    #[DataProvider('unboundStoreReceiptTimes')]
    public function test_unbound_receipt_preserves_credit_and_reconfirmation_needs_no_second_payment(string $provider, bool $hasTime): void
    {
        [$user, $course, $service] = $this->fixture(0, 200);
        $package = $this->storePackage(350);
        $package->forceFill(['apple_enabled' => true, 'apple_product_id' => 'rokn.test.apple'])->save();
        $input = array_replace($this->input($course), ['channel' => $provider]);
        $quote = $service->create($user, $input + ['package_id' => $package->id]);
        $service->authorize($user, $quote['id']);
        $authorizedAt = CourseCheckout::query()->where('public_id', $quote['id'])->sole()->authorized_at;
        $receipt = $this->fund($user, $package);
        $audit = $hasTime ? ($provider === 'apple'
            ? ['purchase_date' => $authorizedAt->copy()->subSecond()->getTimestampMs()]
            : ['purchase_completed_at' => $authorizedAt->copy()->subSecond()->toIso8601String()]) : [];
        $receipt->forceFill(['provider' => $provider, 'provider_payload' => $audit])->save();
        self::assertSame('reconfirm_required', $service->bindStorePurchase($user, $quote['id'], $receipt)['status']);
        self::assertSame(350, (int) $user->fresh()->wallet_purchased_coins);
        self::assertSame(0, CourseEnrollment::query()->count());
        self::assertNull($service->awaitingSettlementSummary($user));
        $replacement = $service->create($user, $input);
        self::assertSame(0, $replacement['deficit']);
        self::assertSame('completed', $service->authorize($user, $replacement['id'])['status']);
        self::assertSame('completed', $service->authorize($user, $replacement['id'])['status']);
        self::assertSame(1, StorePurchase::query()->where('user_id', $user->id)->count());
        self::assertSame(1, CourseEnrollment::query()->where('user_id', $user->id)->count());
        self::assertSame(350 - $replacement['allocation']['paid_coins'], (int) $user->fresh()->wallet_purchased_coins);
    }

    public function test_upgrade_charges_only_the_plan_difference_from_purchased_coins(): void
    {
        [$user, $course, $service] = $this->fixture(1000, 500);
        Coupon::query()->forceCreate(['name_ar' => 'Discount', 'name_en' => 'Discount', 'code' => 'HALFPRICE', 'balance' => 50, 'active' => true]);
        $quote = $service->create($user, $this->input($course) + ['coupon_code' => 'HALFPRICE']);
        self::assertSame(80, $quote['discount_amount']);
        self::assertSame(0, $quote['allocation']['reward_coins']);
        self::assertSame('completed', $service->authorize($user, $quote['id'])['status']);
        $upgrade = $service->create($user, ['course_id' => $course->id, 'access_plan_code' => 'guided', 'mode' => 'upgrade', 'channel' => 'google']);
        self::assertSame(130, $upgrade['promotion']['cap']);
        self::assertSame(80, $upgrade['promotion']['used']);
        self::assertSame(250, $upgrade['final_price']);
        self::assertSame(['paid_coins' => 250, 'reward_coins' => 0], $upgrade['allocation']);
        self::assertSame('completed', $service->authorize($user, $upgrade['id'])['status']);
        self::assertSame(500, (int) $user->fresh()->wallet_reward_coins);
    }

    public function test_free_code_grant_can_buy_plus_then_upgrade_to_pro_without_reward_spend(): void
    {
        [$user, $course, $service] = $this->fixture(1500, 500);
        $course->accessPlans()->where('code', 'guided')->update(['minimum_paid_coins' => 520]);
        $course->accessPlans()->where('code', 'mentor')->update(['minimum_paid_coins' => 720]);
        $grantOrder = Order::query()->create(['user_id' => $user->id, 'course_id' => $course->id,
            'payment_method' => Order::PAYMENT_METHOD_COURSE_CODE, 'amount' => 0, 'discount_amount' => 0,
            'final_amount' => 0, 'status' => Order::STATUS_APPROVED, 'financial_status' => Order::FINANCIAL_SETTLED,
            'approved_at' => now()]);
        $grant = DB::transaction(fn (): array => app(CourseEnrollmentWriter::class)
            ->grantCourseCode((int) $user->id, (int) $course->id, $grantOrder));
        $enrollment = $grant['enrollment'];
        self::assertSame(['guided', 'mentor'], app(CoursePlanUpgradeEligibilityService::class)
            ->availablePlans($course, $enrollment)->pluck('code')->all());

        foreach (['guided' => 650, 'mentor' => 250] as $code => $price) {
            $quote = $service->create($user->fresh(), ['course_id' => $course->id,
                'access_plan_code' => $code, 'mode' => 'upgrade', 'channel' => 'google']);
            self::assertSame($price, $quote['final_price']);
            self::assertSame(['paid_coins' => $price, 'reward_coins' => 0], $quote['allocation']);
            self::assertSame('completed', $service->authorize($user, $quote['id'])['status']);
            self::assertSame('completed', $service->authorize($user, $quote['id'])['status']);
        }
        self::assertSame(600, (int) $user->fresh()->wallet_purchased_coins);
        self::assertSame(500, (int) $user->fresh()->wallet_reward_coins);
        self::assertSame('mentor', $enrollment->fresh()->access_plan_snapshot['code']);
        self::assertSame((int) $grantOrder->id, (int) $enrollment->fresh()->order_id);
    }

    public function test_coupon_purchase_keeps_the_redeemable_code_out_of_wallet_metadata_and_notes(): void
    {
        [$user, $course, $service] = $this->fixture(1000, 0);
        $coupon = Coupon::query()->forceCreate(['name_ar' => 'Discount', 'name_en' => 'Discount', 'code' => 'SECRETHALF', 'balance' => 50, 'active' => true]);
        $quote = $service->create($user, $this->input($course) + ['coupon_code' => 'secrethalf']);
        self::assertSame('completed', $service->authorize($user, $quote['id'])['status']);

        $order = Order::query()->where('user_id', $user->id)->where('course_id', $course->id)->sole();
        $debit = WalletTransaction::query()->findOrFail($order->wallet_transaction_id);
        $bill = Bill::query()->where('order_id', $order->id)->sole();
        // The order keeps its structured attribution; free-form fields and the
        // wallet ledger carry only the coupon id, never the redeemable code.
        self::assertSame((int) $coupon->id, (int) $order->coupon_id);
        self::assertSame((int) $coupon->id, (int) data_get($debit->metadata, 'coupon_id'));
        self::assertArrayNotHasKey('coupon_code', (array) $debit->metadata);
        foreach ([json_encode($debit->metadata, JSON_THROW_ON_ERROR), (string) $order->notes, (string) $bill->notes] as $text) {
            self::assertStringNotContainsStringIgnoringCase('SECRETHALF', $text);
            self::assertStringNotContainsString('Idempotency', $text);
        }
    }

    public static function publicationRevisionCases(): array
    {
        return ['explicit publication' => [1], 'legacy null' => [null], 'legacy zero' => [0]];
    }

    #[DataProvider('publicationRevisionCases')]
    public function test_archiving_a_course_preserves_owned_reads_and_an_authorized_upgrade(?int $publishedRevision): void
    {
        [$user, $course, $service] = $this->fixture(1000, 200);
        $this->withoutMiddleware(WebsiteVisitorCount::class);
        $course->forceFill(['authoring_version' => 1, 'last_published_authoring_version' => $publishedRevision])->save();
        $base = $service->create($user, $this->input($course));
        self::assertSame('completed', $service->authorize($user, $base['id'])['status']);
        $upgrade = $service->create($user, [
            'course_id' => $course->id, 'access_plan_code' => 'guided',
            'mode' => 'upgrade', 'channel' => 'google',
        ]);
        $before = app(WalletService::class)->balances($user->fresh());
        $archived = app(AdminCourseLifecycleService::class)->archive($course, 1);
        self::assertTrue($archived['unlisted']);
        self::assertSame(1, (int) $course->fresh()->last_published_authoring_version);
        self::assertFalse($course->fresh()->isAvailableForNewPurchase());
        self::assertTrue($course->fresh()->isPublishedForLearning());
        $this->actingAs($user, 'api')->getJson('/api/v1/courses/'.$course->id.'/details')->assertOk();
        $this->getJson('/api/v1/courses/'.$course->id.'/full-track-upgrade?target_plan_code=guided')->assertOk();
        self::assertSame(250, $upgrade['final_price']);
        self::assertSame(['paid_coins' => 250, 'reward_coins' => 0], $upgrade['allocation']);
        $completed = $service->authorize($user, $upgrade['id']);
        self::assertSame('completed', $completed['status'], json_encode($completed));
        self::assertSame($completed['purchase']['order_id'], $service->resume($user, $upgrade['id'])['purchase']['order_id']);
        $after = app(WalletService::class)->balances($user->fresh());
        self::assertSame($before['paid'] - 250, $after['paid']);
        self::assertSame($before['reward'], $after['reward']);
        self::assertSame(2, Order::query()->where('course_id', $course->id)->count());
        self::assertSame('guided', CourseEnrollment::query()->where('user_id', $user->id)->firstOrFail()->access_plan_snapshot['code']);
    }

    public function test_hidden_course_allows_a_fresh_owned_upgrade_but_no_new_subscription(): void
    {
        [$owner, $course, $service] = $this->fixture(1000, 200);
        $this->withoutMiddleware(WebsiteVisitorCount::class);
        $base = $service->create($owner, $this->input($course));
        $service->authorize($owner, $base['id']);
        $course->forceFill(['is_catalog_visible' => false])->save();
        $upgrade = $service->create($owner, [
            'course_id' => $course->id, 'access_plan_code' => 'guided',
            'mode' => 'upgrade', 'channel' => 'google',
        ]);
        self::assertSame('completed', $service->authorize($owner, $upgrade['id'])['status']);
        $other = $this->user();
        $this->creditPaid($other, 1000);
        $before = app(WalletService::class)->balances($other->fresh());
        $this->actingAs($other, 'api')->postJson('/api/v1/course-checkouts', $this->input($course))
            ->assertStatus(409)->assertJsonPath('code', 'course_not_available');
        $this->postJson('/api/v1/course-checkouts', [
            'course_id' => $course->id, 'access_plan_code' => 'guided',
            'mode' => 'upgrade', 'channel' => 'google',
        ])->assertStatus(409)->assertJsonPath('code', 'course_access_required');
        self::assertSame($before, app(WalletService::class)->balances($other->fresh()));
        self::assertFalse(CourseEnrollment::query()->where('user_id', $other->id)->exists());
        self::assertFalse(CourseCheckout::query()->where('user_id', $other->id)->exists());
    }

    public function test_a_draft_is_not_made_upgradeable_by_an_existing_enrollment(): void
    {
        [$user, $course, $service] = $this->fixture(1000, 200);
        $this->withoutMiddleware(WebsiteVisitorCount::class);
        $base = $service->create($user, $this->input($course));
        $service->authorize($user, $base['id']);
        $course->forceFill(['is_coming_soon' => true])->save();
        // forceCreate does not hydrate database defaults. Use the persisted
        // editor version, as a real archive form does, not a null cast to zero.
        $course->refresh();
        app(AdminCourseLifecycleService::class)->archive($course, (int) $course->authoring_version);
        self::assertSame(0, (int) $course->fresh()->last_published_authoring_version);
        $before = app(WalletService::class)->balances($user->fresh());
        $this->actingAs($user, 'api')->postJson('/api/v1/course-checkouts', [
            'course_id' => $course->id, 'access_plan_code' => 'guided',
            'mode' => 'upgrade', 'channel' => 'google',
        ])->assertStatus(409)->assertJsonPath('code', 'course_not_available');
        self::assertSame($before, app(WalletService::class)->balances($user->fresh()));
        self::assertSame(1, Order::query()->where('course_id', $course->id)->count());
    }

    private function fixture(int $paid, int $reward): array
    {
        $user = $this->user();
        $course = $this->course(true);
        $this->plans($course);
        if ($paid > 0) {
            $this->creditPaid($user, $paid);
        }
        if ($reward > 0) {
            $this->creditReward($user, $reward);
        }

        return [$user->fresh(), $course, app(CourseCheckoutService::class)];
    }

    public function test_direct_http_quote_only_charges_the_shortfall_even_with_an_old_package_selection(): void
    {
        [$user, $course] = $this->fixture(20, 200);
        $this->withoutMiddleware(WebsiteVisitorCount::class);
        $rate = $this->storePackage(900);
        $rate->forceFill(['direct_enabled' => true, 'price' => '11.11'])->save();
        $input = array_replace($this->input($course), ['channel' => 'direct']);
        foreach ([$input, $input + ['funding_mode' => 'package', 'package_id' => $rate->id]] as $request) {
            $quote = $this->actingAs($user, 'api')->postJson('/api/v1/course-checkouts', $request)->assertOk();
            $quote->assertJsonPath('data.allocation.reward_coins', 80)
                ->assertJsonPath('data.selected_package.coins', 300)
                ->assertJsonPath('data.selected_package.direct_price', 3.33);
        }
    }

    public function test_exact_direct_funding_freezes_the_shortfall_and_survives_rate_changes(): void
    {
        [$user, $course, $service] = $this->fixture(20, 200);
        $package = $this->storePackage(900);
        $package->forceFill(['direct_enabled' => true, 'price' => '11.11'])->save();
        $input = array_replace($this->input($course), [
            'channel' => 'direct', 'funding_mode' => 'exact_shortfall',
        ]);
        $first = $service->create($user, $input);
        self::assertSame(80, $first['allocation']['reward_coins']);
        self::assertSame(300, $first['deficit']);
        self::assertSame(300, $first['recommended_packages'][0]['coins']);
        self::assertEquals(3.33, $first['recommended_packages'][0]['direct_price']);
        self::assertSame((int) $package->id, $first['selected_package']['id']);
        $quote = $first;
        self::assertSame(1, CourseCheckout::query()->where('user_id', $user->id)->count());
        self::assertSame(0, $quote['remaining_purchased_balance']);
        $service->authorize($user, $quote['id']);
        $begun = app(KashierCheckoutOrderService::class)->beginCheckout(
            $user, $package, 'exact-course-funding-test-0001', 3.33, 300, $quote['id']
        );
        $order = $begun['order'];
        self::assertSame(300, $order->packageCoinAmount());
        self::assertSame('3.33', $order->final_amount);
        $service->bindFundingOrder($user, $quote['id'], $order);
        $package->forceFill(['direct_enabled' => false, 'price' => '90.00'])->save();
        app(OrderLifecycleService::class)->approve($order, null, null, true);
        $complete = $service->resume($user, $quote['id']);
        self::assertSame('completed', $complete['status'], json_encode($complete));
        self::assertSame(0, (int) $user->fresh()->wallet_purchased_coins);
        self::assertSame(120, (int) $user->fresh()->wallet_reward_coins);
        self::assertSame(900, (int) $package->fresh()->coins);
        self::assertSame('completed', $service->resume($user, $quote['id'])['status']);
        self::assertSame(1, CourseEnrollment::query()->where('user_id', $user->id)->count());
    }

    public function test_cancelled_course_funding_returns_provider_recovery_before_allowing_fresh_intent(): void
    {
        [$user, $course, $service] = $this->fixture(20, 200);
        $nextCourse = $this->course(true);
        $this->plans($nextCourse);
        $package = $this->storePackage(900);
        $package->forceFill(['direct_enabled' => true, 'price' => '11.11'])->save();
        $direct = ['channel' => 'direct', 'funding_mode' => 'exact_shortfall'];
        $old = $service->create($user, array_replace($this->input($course), $direct));
        $service->authorize($user, $old['id']);

        $gateway = app(KashierCheckoutOrderService::class);
        $requestKey = (string) Str::uuid();
        $order = $gateway->beginCheckout($user, $package, $requestKey, 3.33, 300, $old['id'])['order'];
        $service->bindFundingOrder($user, $old['id'], $order);
        self::assertSame('cancelled', $service->cancel($user, $old['id'])['status']);

        $next = $service->create($user, array_replace($this->input($nextCourse), $direct));
        $service->authorize($user, $next['id']);
        try {
            $gateway->beginCheckout($user, $package, $requestKey, 3.33, 300, $next['id']);
            self::fail('The old order must be reconciled before a fresh payment can open.');
        } catch (KashierCheckoutConflict $conflict) {
            self::assertSame('pending_checkout_exists', $conflict->reason);
        }

        app(KashierOrderSettlementService::class)->cancelPendingOrder($order);
        $retired = $gateway->beginCheckout($user, $package, $requestKey, 3.33, 300, $next['id']);
        self::assertSame('closed', $retired['closed']);
        self::assertSame($order->id, $retired['order']->id);
        self::assertNull(CourseCheckout::query()->where('public_id', $next['id'])->value('funding_order_id'));
        $fresh = $gateway->beginCheckout($user, $package, (string) Str::uuid(), 3.33, 300, $next['id']);
        self::assertNotSame($order->id, $fresh['order']->id);
    }

    public function test_exact_direct_funding_is_not_capped_by_the_pricing_basis_denomination(): void
    {
        [$user, $course, $service] = $this->fixture(0, 200);
        $package = $this->storePackage(100);
        $package->forceFill(['direct_enabled' => true, 'price' => '10.00'])->save();
        $quote = $service->create($user, array_replace($this->input($course), [
            'channel' => 'direct', 'funding_mode' => 'exact_shortfall', 'package_id' => $package->id,
        ]));
        self::assertSame(320, $quote['selected_package']['coins']);
        self::assertEquals(28.80, $quote['selected_package']['direct_price']);
        self::assertSame(80, $quote['allocation']['reward_coins']);
        self::assertSame(0, $quote['remaining_purchased_balance']);
    }

    public function test_exact_direct_quote_binds_the_cheapest_rounded_cash_rate_without_spending(): void
    {
        [$user, $course, $service] = $this->fixture(0, 200);
        $small = $this->storePackage(100);
        $small->forceFill(['direct_enabled' => true, 'price' => '10.00'])->save();
        $best = $this->storePackage(1000);
        $best->forceFill(['direct_enabled' => true, 'price' => '30.00'])->save();
        $equalRate = $this->storePackage(1000);
        $equalRate->forceFill(['direct_enabled' => true, 'price' => '30.00'])->save();
        $quote = $service->create($user, array_replace($this->input($course), [
            'channel' => 'direct', 'funding_mode' => 'exact_shortfall',
        ]));
        self::assertSame((int) $best->id, $quote['selected_package']['id']);
        self::assertSame(320, $quote['selected_package']['coins']);
        self::assertEquals(8.64, $quote['selected_package']['direct_price']);
        self::assertSame(0, $quote['remaining_purchased_balance']);
        self::assertSame('quoted', $quote['status']);
        self::assertSame(0, Order::query()->count());
        self::assertSame(0, CourseEnrollment::query()->count());
        self::assertSame(0, (int) $user->fresh()->wallet_purchased_coins);
        self::assertSame(200, (int) $user->fresh()->wallet_reward_coins);
        self::assertSame('pending_payment', $service->authorize($user, $quote['id'])['status']);
        self::assertSame(0, CourseEnrollment::query()->count());
    }

    public function test_exact_wallet_only_checkout_never_creates_a_funding_order(): void
    {
        [$user, $course, $service] = $this->fixture(500, 200);
        $fundingOrdersBefore = Order::query()->where('payment_method', Order::PAYMENT_METHOD_KASHIER)->count();
        $quote = $service->create($user, array_replace($this->input($course), [
            'channel' => 'direct', 'funding_mode' => 'exact_shortfall',
        ]));
        self::assertSame(0, $quote['deficit']);
        self::assertNull($quote['selected_package']);
        self::assertSame([], $quote['recommended_packages']);
        $complete = $service->authorize($user, $quote['id']);
        self::assertSame('completed', $complete['status'], json_encode($complete));
        self::assertSame($complete['purchase'], $service->resume($user, $quote['id'])['purchase']);
        self::assertSame($fundingOrdersBefore, Order::query()->where('payment_method', Order::PAYMENT_METHOD_KASHIER)->count());
        self::assertSame(180, (int) $user->fresh()->wallet_purchased_coins);
        self::assertSame(120, (int) $user->fresh()->wallet_reward_coins);
    }

    public function test_checkout_events_use_receipt_identity_and_original_times_without_device_sessions(): void
    {
        [$user, $course, $service] = $this->fixture(500, 200);
        $quote = $service->create($user, $this->input($course));
        $service->authorize($user, $quote['id']);
        $checkout = CourseCheckout::query()->where('public_id', $quote['id'])->firstOrFail();
        $before = ProductEvent::query()->orderBy('id')->get();
        self::assertSame(['checkout_quoted', 'purchase_started', 'purchase_completed'], $before->pluck('event_name')->all());
        foreach ($before as $event) {
            self::assertSame((int) $user->id, $event->user_id);
            self::assertSame((int) $course->id, $event->course_id);
            self::assertSame('server', $event->source);
            self::assertNull($event->session_key);
        }
        self::assertTrue($before[0]->occurred_at->equalTo($checkout->created_at));
        self::assertTrue($before[1]->occurred_at->equalTo($checkout->authorized_at));
        self::assertTrue($before[2]->occurred_at->equalTo($checkout->completed_at));
        $this->travel(8)->days();
        // A replay must keep the immutable original time, including when it
        // is outside the client-clock clamp. No additional outbox entry either.
        foreach ($before as $event) {
            app(ProductEventService::class)->recordCourseCheckoutTransition($user, $checkout, $event->event_name);
        }
        $service->resume($user, $quote['id']);
        self::assertSame($before->pluck('event_id')->all(), ProductEvent::query()->orderBy('id')->pluck('event_id')->all());
        self::assertSame(3, OutboxEvent::query()->where('aggregate_type', 'product_event')->count());
    }

    public function test_upgrade_transitions_do_not_emit_first_purchase_events(): void
    {
        [$user, $course, $service] = $this->fixture(2000, 500);
        $base = $service->create($user, $this->input($course));
        $service->authorize($user, $base['id']);
        $before = ProductEvent::query()->pluck('event_id')->all();
        $upgrade = $service->create($user, ['course_id' => $course->id,
            'access_plan_code' => 'guided', 'mode' => 'upgrade', 'channel' => 'google']);
        self::assertSame('completed', $service->authorize($user, $upgrade['id'])['status']);
        $service->resume($user, $upgrade['id']);
        self::assertSame($before, ProductEvent::query()->pluck('event_id')->all());
    }

    public function test_exact_funding_cannot_change_a_native_store_product(): void
    {
        [$user, $course, $service] = $this->fixture(0, 200);
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('checkout_funding_mode_invalid');
        $service->create($user, $this->input($course) + ['funding_mode' => 'exact_shortfall']);
    }

    public function test_exact_http_payment_rejects_full_package_and_retains_pending_recovery(): void
    {
        [$user, $course, $service] = $this->fixture(0, 200);
        $this->withoutMiddleware([AppFrontNameSpace::class, WebsiteVisitorCount::class]);
        Http::preventStrayRequests();
        $package = $this->storePackage(900);
        $package->forceFill(['direct_enabled' => true, 'price' => '11.11'])->save();
        $quote = $service->create($user, array_replace($this->input($course), [
            'channel' => 'direct', 'funding_mode' => 'exact_shortfall', 'package_id' => $package->id,
        ]));
        $service->authorize($user, $quote['id']);
        $payload = ['package_id' => $package->id, 'expected_coins' => 900, 'expected_amount' => 10,
            'course_checkout_id' => $quote['id'], 'checkout_surface' => 'browser',
            'idempotency_key' => 'exact-course-http-contract-0001'];
        $this->actingAs($user, 'api')->postJson('/api/v1/payment/initiate', $payload)->assertStatus(409);
        self::assertSame(0, Order::query()->where('package_id', $package->id)->count());
        $payload['expected_coins'] = 320;
        $payload['expected_amount'] = 3.56;
        $response = $this->postJson('/api/v1/payment/initiate', $payload)->assertOk();
        $order = Order::query()->where('order_ref', $response->json('data.order_ref'))->firstOrFail();
        self::assertSame('3.56', $order->final_amount);
        self::assertSame(320, $order->packageCoinAmount());
        $gatewayUrl = $this->get($response->json('data.payment_url'))->assertStatus(303)->headers->get('Location');
        parse_str(parse_url($gatewayUrl, PHP_URL_QUERY), $query);
        self::assertSame('3.56', $query['amount']);
        $this->postJson('/api/v1/payment/initiate', $payload)->assertOk();
        self::assertSame(1, Order::query()->where('package_id', $package->id)->count());
        $this->travel(16)->minutes();
        $second = $service->create($user, $this->input($course));
        $this->postJson('/api/v1/course-checkouts/'.$second['id'].'/authorize')->assertStatus(409)
            ->assertJsonPath('data.active_checkout.id', $quote['id']);
    }

    public function test_http_gets_are_read_only_and_another_account_cannot_resume(): void
    {
        [$user, $course] = $this->fixture(500, 200);
        $this->withoutMiddleware(WebsiteVisitorCount::class);
        $quote = $this->actingAs($user, 'api')->postJson('/api/v1/course-checkouts', $this->input($course))->assertOk()->json('data');
        $this->getJson('/api/v1/course-checkouts/'.$quote['id'])->assertOk()->assertJsonPath('data.status', 'quoted');
        self::assertSame(0, CourseEnrollment::query()->count());
        $other = $this->user();
        $this->actingAs($other, 'api')->postJson('/api/v1/course-checkouts/'.$quote['id'].'/resume')->assertNotFound();
        $this->actingAs($user, 'api')->postJson('/api/v1/course-checkouts/'.$quote['id'].'/authorize')->assertOk()->assertJsonPath('data.status', 'completed');
        $this->postJson('/api/v1/course-checkouts/'.$quote['id'].'/authorize')->assertOk()->assertJsonPath('data.status', 'completed');
        self::assertSame(1, CourseEnrollment::query()->count());
    }

    public function test_legacy_purchase_can_use_rewards_but_upgrade_quote_cannot(): void
    {
        [$user, $course] = $this->fixture(1000, 500);
        $this->withoutMiddleware(WebsiteVisitorCount::class);
        $this->actingAs($user, 'api')->postJson('/api/v1/courses/authorize', [
            'course_id' => $course->id, 'access_plan_code' => 'basic', 'expected_price' => 400,
            'idempotency_key' => 'legacy-new-policy-0001',
        ])->assertOk()->assertJsonPath('data.reward_contribution_cap_per_course', 80)
            ->assertJsonPath('data.reward_contribution_remaining_for_course', 0);
        $this->getJson('/api/v1/courses/'.$course->id.'/full-track-upgrade?target_plan_code=guided')
            ->assertOk()->assertJsonPath('data.reward_contribution_cap_per_course', 0)
            ->assertJsonPath('data.reward_contribution_remaining_for_course', 0);
    }

    public function test_verified_store_endpoint_explicitly_fulfills_authorized_checkout_once(): void
    {
        [$user, $course, $service] = $this->fixture(0, 200);
        $this->withoutMiddleware(WebsiteVisitorCount::class);
        $package = $this->storePackage(350);
        $quote = $service->create($user, $this->input($course) + ['package_id' => $package->id]);
        $service->authorize($user, $quote['id']);
        $binding = app(StoreBillingAccountIdentity::class)->google($user);
        $gateway = $this->mock(StorePurchaseProviderGateway::class);
        $gateway->shouldReceive('verify')->once()->andReturn(new VerifiedStorePurchase(
            provider: 'google', productId: $package->google_product_id, externalTransactionId: 'GPA-checkout-test',
            environment: 'test', auditPayload: ['purchase_completed_at' => now()->addSecond()->toIso8601String()], accountBinding: $binding));
        $gateway->shouldReceive('consumeGoogle')->andReturnNull();
        $body = ['provider' => 'google', 'product_id' => $package->google_product_id, 'purchase_token' => 'isolated-checkout-test-token', 'checkout_id' => $quote['id']];
        $first = $this->actingAs($user, 'api')->postJson('/api/v1/store-purchases/verify', $body)->assertOk();
        $first->assertJsonPath('data.credited', true)->assertJsonPath('data.checkout.status', 'completed')
            ->assertJsonPath('data.wallet.purchased_balance', 30)->assertJsonPath('data.wallet.reward_balance', 120);
        $this->postJson('/api/v1/store-purchases/verify', $body)->assertOk()->assertJsonPath('data.checkout.status', 'completed');
        self::assertSame(1, CourseEnrollment::query()->count());
        self::assertSame(120, (int) $user->fresh()->wallet_reward_coins);
    }

    public function test_direct_pending_funding_does_not_enroll_until_verified_approval(): void
    {
        [$user, $course, $service] = $this->fixture(0, 200);
        $package = $this->storePackage(350);
        $package->forceFill(['direct_enabled' => true])->save();
        $input = $this->input($course);
        $input['channel'] = 'direct';
        $input['package_id'] = $package->id;
        $quote = $service->create($user, $input);
        $service->authorize($user, $quote['id']);
        $order = Order::query()->create(['user_id' => $user->id, 'package_id' => $package->id, 'package_coins' => 350,
            'payment_method' => Order::PAYMENT_METHOD_KASHIER, 'amount' => 90, 'final_amount' => 90,
            'status' => Order::STATUS_PENDING, 'financial_status' => Order::FINANCIAL_PENDING]);
        self::assertSame('pending_payment', $service->bindFundingOrder($user, $quote['id'], $order)['status']);
        self::assertSame(0, CourseEnrollment::query()->count());
        self::assertSame(0, ProductEvent::query()->where('event_name', 'purchase_completed')->count());
        app(OrderLifecycleService::class)->approve($order, null, null, true);
        // This is the webhook/recovery path with no mobile hook or open sheet.
        $service->resumeFundingOrder($order->fresh());
        self::assertSame(1, ProductEvent::query()->where('event_name', 'purchase_completed')->where('source', 'server')->count());
        self::assertSame('completed', $service->show($user, $quote['id'])['status']);
        self::assertSame(1, CourseEnrollment::query()->count());
        self::assertSame('completed', $service->bindFundingOrder($user, $quote['id'], $order->fresh())['status']);
        self::assertSame(1, CourseEnrollment::query()->count());
        $service->resumeFundingOrder($order->fresh());
        self::assertSame(1, ProductEvent::query()->where('event_name', 'purchase_completed')->count());
    }

    public function test_google_signed_profile_is_recovered_without_device_checkout_id(): void
    {
        [$user, $course, $service] = $this->fixture(0, 200);
        $this->withoutMiddleware(WebsiteVisitorCount::class);
        $package = $this->storePackage(350);
        $quote = $service->create($user, $this->input($course) + ['package_id' => $package->id]);
        $service->authorize($user, $quote['id']);
        $binding = app(StoreBillingAccountIdentity::class)->google($user);
        $gateway = $this->mock(StorePurchaseProviderGateway::class);
        $gateway->shouldReceive('verify')->once()->andReturn(new VerifiedStorePurchase(
            provider: 'google', productId: $package->google_product_id, externalTransactionId: 'GPA-profile-recovery',
            environment: 'test', auditPayload: ['purchase_completed_at' => now()->addSecond()->toIso8601String(),
                'checkout_profile_id' => $quote['id']], accountBinding: $binding));
        $gateway->shouldReceive('consumeGoogle')->andReturnNull();
        $this->actingAs($user, 'api')->postJson('/api/v1/store-purchases/verify', [
            'provider' => 'google', 'product_id' => $package->google_product_id, 'purchase_token' => 'profile-recovery-test-token',
        ])->assertOk()->assertJsonPath('data.credited', true);
        // The RefreshDatabase outer transaction defers afterCommit callbacks;
        // exercise the same persistent profile recovery used after a crash.
        $this->artisan('courses:resume-checkouts')->assertExitCode(0);
        self::assertSame('completed', $service->show($user, $quote['id'])['status']);
        $this->artisan('courses:resume-checkouts')->assertExitCode(0);
        self::assertSame(1, CourseEnrollment::query()->count());
    }

    public function test_returning_after_a_captured_kashier_payment_recovers_the_bound_course_once(): void
    {
        [$user, $course, $service] = $this->fixture(0, 200);
        $this->withoutMiddleware([AppFrontNameSpace::class, WebsiteVisitorCount::class]);
        Http::preventStrayRequests();
        $package = $this->storePackage(350);
        $package->forceFill(['direct_enabled' => true])->save();
        $input = array_replace($this->input($course), ['channel' => 'direct', 'package_id' => $package->id]);
        $quote = $service->create($user, $input);
        $service->authorize($user, $quote['id']);
        $payment = $this->actingAs($user, 'api')->postJson('/api/v1/payment/initiate', [
            'package_id' => $package->id, 'expected_coins' => 350, 'expected_amount' => 90,
            'course_checkout_id' => $quote['id'], 'checkout_surface' => 'browser',
            'idempotency_key' => 'course-return-test-0001',
        ])->assertOk();
        $reference = $payment->json('data.order_ref');
        $order = Order::query()->where('order_ref', $reference)->firstOrFail();

        $interruptEnrollment = true;
        DB::connection()->beforeExecuting(static function (string $sql) use (&$interruptEnrollment): void {
            if ($interruptEnrollment && preg_match('/^insert into [`"]course_enrollments[`"] /i', $sql)) {
                $interruptEnrollment = false;
                throw new \RuntimeException('Simulated enrollment write interruption');
            }
        });
        app(OrderLifecycleService::class)->approve($order, null, null, true);
        self::assertFalse($interruptEnrollment);
        self::assertSame('pending_payment', $service->show($user, $quote['id'])['status']);
        self::assertSame(350, (int) $user->fresh()->wallet_purchased_coins);
        $this->getJson('/api/v1/payment/status/'.$reference)->assertOk()
            ->assertJsonPath('data.financial_status', Order::FINANCIAL_SETTLED);
        self::assertSame(0, CourseEnrollment::query()->where('user_id', $user->id)->count());

        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->postJson('/api/v1/payment/reconcile/'.$reference)->assertOk()
                ->assertJsonPath('data.financial_status', Order::FINANCIAL_SETTLED);
            self::assertSame('completed', $service->show($user, $quote['id'])['status']);
        }
        self::assertSame(1, CourseEnrollment::query()->where('user_id', $user->id)->count());
        self::assertSame(1, Order::query()->where('user_id', $user->id)->where('package_id', $package->id)->count());
        self::assertSame(1, ProductEvent::query()->where('event_name', 'purchase_completed')->count());
        self::assertSame(30, (int) $user->fresh()->wallet_purchased_coins);
        self::assertSame(120, (int) $user->fresh()->wallet_reward_coins);
        Http::assertNothingSent();
    }

    public function test_direct_http_binding_replays_completed_order_and_wrong_owner_rolls_back_new_order(): void
    {
        [$user, $course, $service] = $this->fixture(0, 200);
        $this->withoutMiddleware([AppFrontNameSpace::class, WebsiteVisitorCount::class]);
        Http::preventStrayRequests();
        $package = $this->storePackage(350);
        $package->forceFill(['direct_enabled' => true])->save();
        $input = $this->input($course);
        $input['channel'] = 'direct';
        $input['package_id'] = $package->id;
        $quote = $service->create($user, $input);
        $service->authorize($user, $quote['id']);
        $payload = ['package_id' => $package->id, 'expected_coins' => 350, 'expected_amount' => 90,
            'course_checkout_id' => $quote['id'], 'idempotency_key' => 'direct-checkout-contract-test-0001'];
        $first = $this->actingAs($user, 'api')->postJson('/api/v1/payment/initiate', $payload)->assertOk();
        $order = Order::query()->where('order_ref', $first->json('data.order_ref'))->firstOrFail();
        app(OrderLifecycleService::class)->approve($order, null, null, true);
        $service->resumeFundingOrder($order->fresh());
        $this->postJson('/api/v1/payment/initiate', $payload)->assertOk();
        self::assertSame(1, CourseEnrollment::query()->count());
        self::assertSame(1, Order::query()->where('package_id', $package->id)->count());
        $other = $this->user();
        $payload['idempotency_key'] = 'different-owner-direct-attempt-0001';
        $this->actingAs($other, 'api')->postJson('/api/v1/payment/initiate', $payload)
            ->assertForbidden()->assertJsonPath('code', 'course_checkout_unavailable');
        self::assertFalse(Order::query()->where('user_id', $other->id)->exists());
    }

    public function test_browser_checkout_issues_a_scoped_domain_page_without_browser_login(): void
    {
        [$user, $course, $service] = $this->fixture(0, 200);
        $this->withoutMiddleware([AppFrontNameSpace::class, WebsiteVisitorCount::class]);
        Http::preventStrayRequests();
        $package = $this->storePackage(350);
        $package->forceFill(['direct_enabled' => true])->save();
        $input = $this->input($course);
        $input['channel'] = 'direct';
        $input['package_id'] = $package->id;
        $quote = $service->create($user, $input);
        $service->authorize($user, $quote['id']);
        $payload = ['package_id' => $package->id, 'expected_coins' => 350, 'expected_amount' => 90,
            'course_checkout_id' => $quote['id'], 'checkout_surface' => 'browser',
            'idempotency_key' => 'course-browser-checkout-test-0001'];
        $first = $this->actingAs($user, 'api')->postJson('/api/v1/payment/initiate', $payload)->assertOk();
        $url = $first->json('data.payment_url');
        self::assertStringContainsString('/course-payment/'.$quote['id'].'?', $url);
        self::assertSame(parse_url(route('landing'), PHP_URL_HOST), parse_url($url, PHP_URL_HOST));
        self::assertStringNotContainsString('token=', $url);
        $order = Order::query()->where('order_ref', $first->json('data.order_ref'))->firstOrFail();
        self::assertSame($order->id, CourseCheckout::query()->where('public_id', $quote['id'])->firstOrFail()->funding_order_id);
        self::assertSame(0, CourseEnrollment::query()->count());
        $this->app['auth']->forgetGuards();
        $handoff = $this->get($url)->assertStatus(303)
            ->assertHeader('Referrer-Policy', 'no-referrer');
        $gatewayUrl = $handoff->headers->get('Location');
        self::assertSame('checkout.kashier.io', parse_url($gatewayUrl, PHP_URL_HOST));
        parse_str(parse_url($gatewayUrl, PHP_URL_QUERY), $gatewayQuery);
        self::assertSame($order->order_ref, $gatewayQuery['orderId']);
        self::assertSame('90.00', $gatewayQuery['amount']);
        self::assertSame(route('payment.callback'), $gatewayQuery['merchantRedirect']);
        self::assertSame(0, CourseEnrollment::query()->count());
        $this->get(str_replace('order='.$order->id, 'order=999999', $url))->assertForbidden();
        $this->get(route('course-payment.show', ['checkoutId' => $quote['id'], 'order' => $order->id]))->assertForbidden();
        $this->actingAs($user, 'api')->postJson('/api/v1/payment/initiate', $payload)->assertOk();
        self::assertSame(1, Order::query()->where('package_id', $package->id)->count());
        app(OrderLifecycleService::class)->approve($order, null, null, true);
        $service->resumeFundingOrder($order->fresh());
        $this->get($url)->assertStatus(410);
        self::assertSame('completed', $service->show($user, $quote['id'])['status']);
        self::assertSame(1, CourseEnrollment::query()->count());
        $this->postJson('/api/v1/payment/initiate', $payload)->assertOk()->assertJsonPath('data.checkout_state', 'paid');
        self::assertSame(1, CourseEnrollment::query()->count());
    }

    public function test_browser_checkout_requires_a_course_and_rejects_wrong_owner(): void
    {
        [$user, $course, $service] = $this->fixture(0, 200);
        $this->withoutMiddleware([AppFrontNameSpace::class, WebsiteVisitorCount::class]);
        $package = $this->storePackage(350);
        $package->forceFill(['direct_enabled' => true])->save();
        $payload = ['package_id' => $package->id, 'checkout_surface' => 'browser',
            'idempotency_key' => 'course-browser-owner-test-0001'];
        $this->actingAs($user, 'api')->postJson('/api/v1/payment/initiate', $payload)->assertStatus(422);
        $this->postJson('/api/v1/payment/initiate', ['package_id' => $package->id])
            ->assertStatus(422)->assertJsonPath('code', 'validation_error');
        foreach (['/recharge', '/recharge/auth/google', '/recharge/orders/old'] as $path) {
            $this->get($path)->assertNotFound();
        }
        $this->post('/recharge/checkout')->assertNotFound();
        self::assertSame(0, Order::count());
        $input = $this->input($course);
        $input['channel'] = 'direct';
        $input['package_id'] = $package->id;
        $quote = $service->create($user, $input);
        $service->authorize($user, $quote['id']);
        $payload['course_checkout_id'] = $quote['id'];
        $other = $this->user();
        $this->actingAs($other, 'api')->postJson('/api/v1/payment/initiate', $payload)->assertForbidden();
        self::assertFalse(Order::query()->where('user_id', $other->id)->exists());
    }

    public function test_issued_direct_payment_outlives_the_quote_and_late_settlement_fulfills_once(): void
    {
        [$user, $course, $service] = $this->fixture(0, 200);
        $this->withoutMiddleware([AppFrontNameSpace::class, WebsiteVisitorCount::class]);
        Http::preventStrayRequests();
        $package = $this->storePackage(350);
        $package->forceFill(['direct_enabled' => true])->save();
        $input = $this->input($course);
        $input['channel'] = 'direct';
        $input['package_id'] = $package->id;
        $quote = $service->create($user, $input);
        $service->authorize($user, $quote['id']);
        $payload = ['package_id' => $package->id, 'expected_coins' => 350, 'expected_amount' => 90,
            'course_checkout_id' => $quote['id'], 'checkout_surface' => 'browser',
            'idempotency_key' => 'course-browser-late-settlement-0001'];
        $first = $this->actingAs($user, 'api')->postJson('/api/v1/payment/initiate', $payload)->assertOk();
        $order = Order::query()->where('order_ref', $first->json('data.order_ref'))->firstOrFail();
        $url = $first->json('data.payment_url');

        $this->travel(16)->minutes();
        self::assertSame('pending_payment', $service->resume($user, $quote['id'])['status']);
        self::assertTrue($service->show($user, $quote['id'])['payment']['can_resume']);
        self::assertSame($quote['id'], $service->latest($user, $course->id)['id']);
        $this->get($url)->assertStatus(303);
        $this->postJson('/api/v1/payment/initiate', $payload)->assertOk();
        self::assertSame(1, Order::query()->where('package_id', $package->id)->count());

        $another = $service->create($user, $input);
        try {
            $service->authorize($user, $another['id']);
            self::fail('A bound payment must not be replaced by a second payment');
        } catch (\DomainException $exception) {
            self::assertSame('checkout_already_pending', $exception->getMessage());
        }

        $this->travel(31)->minutes();
        self::assertFalse($service->show($user, $quote['id'])['payment']['can_resume']);
        // Expiry disables reopening, not a verified payment already in flight.
        app(OrderLifecycleService::class)->approve($order, null, null, true);
        $service->resumeFundingOrder($order->fresh());
        $completed = $service->resume($user, $quote['id']);
        self::assertSame('completed', $completed['status']);
        self::assertSame($completed['purchase'], $service->resume($user, $quote['id'])['purchase']);
        self::assertSame(1, CourseEnrollment::query()->where('user_id', $user->id)->count());
        self::assertSame(30, (int) $user->fresh()->wallet_purchased_coins);
        self::assertSame(120, (int) $user->fresh()->wallet_reward_coins);
        $this->travelBack();
    }

    public function test_cancelled_direct_payment_can_credit_but_cannot_activate_a_course(): void
    {
        [$user, $course, $service] = $this->fixture(0, 200);
        $package = $this->storePackage(350);
        $package->forceFill(['direct_enabled' => true])->save();
        $input = $this->input($course);
        $input['channel'] = 'direct';
        $input['package_id'] = $package->id;
        $quote = $service->create($user, $input);
        $service->authorize($user, $quote['id']);
        $order = Order::query()->create(['user_id' => $user->id, 'package_id' => $package->id,
            'package_coins' => 350, 'payment_method' => Order::PAYMENT_METHOD_KASHIER,
            'amount' => 90, 'final_amount' => 90, 'status' => Order::STATUS_PENDING,
            'financial_status' => Order::FINANCIAL_PENDING]);
        $service->bindFundingOrder($user, $quote['id'], $order);
        $service->cancel($user, $quote['id']);
        app(OrderLifecycleService::class)->approve($order, null, null, true);
        $service->resumeFundingOrder($order->fresh());
        self::assertSame('cancelled', $service->resume($user, $quote['id'])['status']);
        self::assertSame(350, (int) $user->fresh()->wallet_purchased_coins);
        self::assertSame(200, (int) $user->fresh()->wallet_reward_coins);
        self::assertSame(0, CourseEnrollment::query()->where('user_id', $user->id)->count());
    }

    public function test_changed_capabilities_same_price_and_revision_invalidate_consent(): void
    {
        [$user, $course, $service] = $this->fixture(500, 200);
        $quote = $service->create($user, $this->input($course));
        $course->accessPlans()->where('code', 'basic')->update(['certificate_enabled' => false]);
        self::assertSame('reconfirm_required', $service->authorize($user, $quote['id'])['status']);
        self::assertSame(700, (int) $user->fresh()->wallet_coins);
        self::assertSame(0, CourseEnrollment::query()->count());
    }

    public function test_paid_floor_can_reduce_promotional_reward_allowance(): void
    {
        [$user, $course, $service] = $this->fixture(500, 200);
        $course->accessPlans()->where('code', 'basic')->update(['minimum_paid_coins' => 390]);
        $quote = $service->create($user, $this->input($course));
        self::assertSame(['paid_coins' => 390, 'reward_coins' => 10], $quote['allocation']);
        self::assertSame('completed', $service->authorize($user, $quote['id'])['status']);
        self::assertSame(110, (int) $user->fresh()->wallet_purchased_coins);
    }

    public function test_reward_heavy_old_receipt_cannot_upgrade_below_target_paid_floor(): void
    {
        [$user, $course, $service] = $this->fixture(2000, 500);
        $this->withoutMiddleware(WebsiteVisitorCount::class);
        $course->accessPlans()->where('code', 'basic')->update(['price_coins' => 900]);
        $course->accessPlans()->where('code', 'mentor')->update(['price_coins' => 1000, 'minimum_paid_coins' => 950]);
        $quote = $service->create($user, $this->input($course));
        self::assertSame(720, $quote['allocation']['paid_coins']);
        self::assertSame('completed', $service->authorize($user, $quote['id'])['status']);
        $balance = (int) $user->fresh()->wallet_coins;
        $this->actingAs($user, 'api')->getJson('/api/v1/courses/'.$course->id.'/full-track-upgrade?target_plan_code=mentor')
            ->assertStatus(409)->assertJsonPath('code', 'full_track_upgrade_paid_floor_unfunded');
        try {
            app(CoursePlanUpgradeAction::class)
                ->execute($user->fresh(), $course, 'mentor', 'unfunded-upgrade-test-0001', 100, null);
            self::fail('An unfunded paid floor must refuse the upgrade.');
        } catch (CourseCheckoutRejected $exception) {
            self::assertSame(CourseCheckoutRejected::FULL_TRACK_UPGRADE_PAID_FLOOR_UNFUNDED, $exception->reason);
        }
        $this->postJson('/api/v1/course-checkouts', ['course_id' => $course->id, 'access_plan_code' => 'mentor', 'mode' => 'upgrade', 'channel' => 'google'])
            ->assertStatus(409)->assertJsonPath('code', 'full_track_upgrade_paid_floor_unfunded');
        self::assertSame($balance, (int) $user->fresh()->wallet_coins);
        self::assertSame('basic', CourseEnrollment::query()->where('user_id', $user->id)->firstOrFail()->access_plan_snapshot['code']);
        self::assertSame(1, Order::query()->where('course_id', $course->id)->count());
    }

    public function test_projects_only_higher_plan_is_upgradeable_but_basic_is_never_an_upgrade(): void
    {
        [$user, $course, $service] = $this->fixture(2000, 500);
        $this->withoutMiddleware(WebsiteVisitorCount::class);
        $course->accessPlans()->where('code', 'basic')->update(['projects_enabled' => false, 'certificate_enabled' => false]);
        $course->accessPlans()->where('code', 'guided')->update(['chat_enabled' => false, 'chat_message_limit' => 0,
            'chat_token_budget' => 0, 'ai_budget_usd' => 0, 'request_reserve_usd' => 0,
            'projects_enabled' => true, 'certificate_enabled' => true]);
        $base = $service->create($user, $this->input($course));
        self::assertSame('completed', $service->authorize($user, $base['id'])['status']);
        $this->actingAs($user, 'api')->getJson('/api/v1/courses/'.$course->id.'/full-track-upgrade?target_plan_code=guided&required_feature=project_submission')
            ->assertOk()->assertJsonPath('data.target_plan_code', 'guided');
        $upgrade = $service->create($user, ['course_id' => $course->id, 'access_plan_code' => 'guided', 'mode' => 'upgrade', 'channel' => 'google', 'required_feature' => 'project_submission']);
        self::assertSame('completed', $service->authorize($user, $upgrade['id'])['status']);
        $this->postJson('/api/v1/course-checkouts', ['course_id' => $course->id, 'access_plan_code' => 'basic', 'mode' => 'upgrade', 'channel' => 'google', 'required_feature' => 'project_submission'])
            ->assertStatus(409)->assertJsonPath('code', 'full_track_upgrade_not_available');
        self::assertSame('guided', CourseEnrollment::query()->where('user_id', $user->id)->firstOrFail()->access_plan_snapshot['code']);
    }

    public function test_http_refusal_of_a_second_payment_names_the_pending_checkout(): void
    {
        [$user, $course, $service] = $this->fixture(0, 200);
        $this->withoutMiddleware(WebsiteVisitorCount::class);
        $package = $this->storePackage(350);
        $first = $service->create($user, $this->input($course) + ['package_id' => $package->id]);
        $second = $service->create($user, $this->input($course) + ['package_id' => $package->id]);
        $service->authorize($user, $first['id']);
        $before = [(int) $user->fresh()->wallet_coins, WalletTransaction::query()->count(), Order::query()->count()];

        $this->actingAs($user, 'api')->postJson('/api/v1/course-checkouts/'.$second['id'].'/authorize')
            ->assertStatus(409)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', CourseCheckoutRejected::CHECKOUT_ALREADY_PENDING)
            ->assertJsonPath('retryable', false)
            ->assertJsonPath('data.active_checkout', ['id' => $first['id'], 'course_id' => (int) $course->id]);

        self::assertSame('quoted', $service->show($user, $second['id'])['status']);
        self::assertSame($before, [(int) $user->fresh()->wallet_coins, WalletTransaction::query()->count(), Order::query()->count()]);
    }

    public function test_upgrade_quote_refuses_a_learner_without_the_course_and_reports_the_top_plan_as_active(): void
    {
        [$user, $course, $service] = $this->fixture(2000, 0);
        $this->withoutMiddleware(WebsiteVisitorCount::class);
        $this->actingAs($user, 'api')->getJson('/api/v1/courses/'.$course->id.'/full-track-upgrade')
            ->assertForbidden()
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', CourseCheckoutRejected::COURSE_ACCESS_REQUIRED);

        $mentor = $service->create($user, array_replace($this->input($course), ['access_plan_code' => 'mentor']));
        self::assertSame('completed', $service->authorize($user, $mentor['id'])['status']);
        $before = [(int) $user->fresh()->wallet_coins, WalletTransaction::query()->count(), Order::query()->count()];

        $this->getJson('/api/v1/courses/'.$course->id.'/full-track-upgrade')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('code', 'full_track_already_available')
            ->assertJsonPath('data.already_upgraded', true)
            ->assertJsonPath('data.upgrade_available', false)
            ->assertJsonPath('data.available_plan_codes', [])
            ->assertJsonPath('data.chat_available', true)
            ->assertJsonPath('data.course_revision', 1);
        $this->getJson('/api/v1/courses/'.$course->id.'/full-track-upgrade?target_plan_code=mentor')
            ->assertStatus(409)
            ->assertJsonPath('code', CourseCheckoutRejected::FULL_TRACK_UPGRADE_NOT_AVAILABLE);

        self::assertSame($before, [(int) $user->fresh()->wallet_coins, WalletTransaction::query()->count(), Order::query()->count()]);
    }

    public function test_an_existing_pending_intent_is_not_silently_replaced(): void
    {
        [$user, $course, $service] = $this->fixture(0, 200);
        $package = $this->storePackage(350);
        $first = $service->create($user, $this->input($course) + ['package_id' => $package->id]);
        $second = $service->create($user, $this->input($course) + ['package_id' => $package->id]);
        $service->authorize($user, $first['id']);
        try {
            $service->authorize($user, $second['id']);
            self::fail('A second payment authorization must require explicit cancellation');
        } catch (\DomainException $exception) {
            self::assertSame('checkout_already_pending', $exception->getMessage());
        }
        self::assertSame('pending_payment', $service->show($user, $first['id'])['status']);
        self::assertSame('quoted', $service->show($user, $second['id'])['status']);
        self::assertSame(0, CourseEnrollment::query()->count());
    }

    public function test_pending_lookup_and_cross_course_conflict_keep_recovery_visible_to_its_owner(): void
    {
        [$user, $course, $service] = $this->fixture(0, 200);
        $this->withoutMiddleware(WebsiteVisitorCount::class);
        $package = $this->storePackage(350);
        $first = $service->create($user, $this->input($course) + ['package_id' => $package->id]);
        $service->authorize($user, $first['id']);
        $newer = $service->create($user, $this->input($course) + ['package_id' => $package->id]);
        CourseCheckout::query()->where('public_id', $newer['id'])->firstOrFail()->forceFill(['status' => 'reconfirm_required'])->save();
        self::assertSame($first['id'], $service->latest($user, $course->id)['id']);
        $otherCourse = $this->course(true);
        $this->plans($otherCourse);
        $other = $service->create($user, $this->input($otherCourse) + ['package_id' => $package->id]);
        $this->actingAs($user, 'api')->postJson('/api/v1/course-checkouts/'.$other['id'].'/authorize')
            ->assertStatus(409)->assertJsonPath('data.active_checkout.id', $first['id'])
            ->assertJsonPath('data.active_checkout.course_id', (int) $course->id);
        $this->travel(16)->minutes();
        self::assertSame($newer['id'], $service->latest($user, $course->id)['id']);
        $this->travelBack();
    }

    public function test_reversed_funding_never_auto_enrolls_and_inactive_accounts_never_auto_spend(): void
    {
        [$user, $course, $service] = $this->fixture(0, 200);
        $package = $this->storePackage(350);
        $quote = $service->create($user, $this->input($course) + ['package_id' => $package->id]);
        $service->authorize($user, $quote['id']);
        $receipt = $this->fund($user, $package);
        $receipt->order->forceFill(['financial_status' => Order::FINANCIAL_REFUNDED, 'reversed_at' => now()])->save();
        self::assertSame('checkout_funding_not_effective', $service->bindStorePurchase($user, $quote['id'], $receipt)['error_code']);
        self::assertSame(0, CourseEnrollment::query()->count());
        [$other, $otherCourse] = $this->fixture(500, 200);
        $otherQuote = $service->create($other, $this->input($otherCourse));
        $other->forceFill(['active' => false])->save();
        self::assertSame('reconfirm_required', $service->authorize($other, $otherQuote['id'])['status']);
        self::assertSame(700, (int) $other->fresh()->wallet_coins);
    }

    public function test_refund_hides_only_the_badge_for_the_suspended_course_until_repayment(): void
    {
        [$user, $course, $service] = $this->fixture(400, 0);
        $funding = Order::query()->where('user_id', $user->id)->whereNotNull('package_id')->sole();
        $otherCourse = $this->course(true);
        $this->plans($otherCourse);
        $this->creditPaid($user, 400);
        $level = Level::query()->create([
            'name_ar' => 'شارة اختبار',
            'name_en' => 'Test badge',
            'order' => 1,
            'badge_image' => 'https://assets.example.test/test-badge.png',
        ]);
        foreach ([$course, $otherCourse] as $badgeCourse) {
            $badgeCourse->forceFill(['awards_badge' => true, 'badge_track' => 'professional', 'level_id' => $level->id])->save();
            $quote = $service->create($user, array_replace($this->input($badgeCourse), ['channel' => 'direct']));
            self::assertSame('completed', $service->authorize($user, $quote['id'])['status']);
            app(AwardLevelBadge::class)->handle(new CourseCompleted($user, $badgeCourse));
        }

        $profileUrl = '/api/v1/user/profile?include_badges=1';
        $this->actingAs($user->fresh(), 'api')->getJson($profileUrl)->assertOk()->assertJsonCount(2, 'data.earned_badges');

        $orders = app(OrderLifecycleService::class);
        $refund = $orders->registerReversal($funding, Order::FINANCIAL_REFUNDED, 'Verified refund', 'badge:refund');
        $access = app(CourseEntitlementService::class);
        self::assertFalse($access->hasLearningAccess($user->id, $course->id));
        self::assertTrue($access->hasLearningAccess($user->id, $otherCourse->id));
        $this->actingAs($user->fresh(), 'api')->getJson($profileUrl)
            ->assertOk()
            ->assertJsonCount(1, 'data.earned_badges')
            ->assertJsonPath('data.earned_badges.0.course_id', $otherCourse->id);
        $this->assertDatabaseCount('user_level', 2);

        $orders->resolveFinancialReview($refund, 'repaid', 'badge:repayment');
        self::assertTrue($access->hasLearningAccess($user->id, $course->id));
        $this->actingAs($user->fresh(), 'api')->getJson($profileUrl)->assertOk()->assertJsonCount(2, 'data.earned_badges');
    }

    public function test_coupon_lookup_is_an_indexed_equality_on_the_stored_normalized_code(): void
    {
        [$user, $course, $service] = $this->fixture(1000, 0);
        $coupon = Coupon::query()->forceCreate(['name_ar' => 'Discount', 'name_en' => 'Discount',
            'code' => " half\u{200F}price\u{0665} ", 'balance' => 50, 'active' => true]);
        self::assertSame('HALFPRICE5', $coupon->fresh()->code);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $quote = $service->create($user, $this->input($course) + ['coupon_code' => 'halfprice5']);
        $couponSql = collect(DB::getQueryLog())->pluck('query')
            ->filter(fn (string $sql): bool => str_contains($sql, 'coupons'))->implode("\n");
        DB::disableQueryLog();

        self::assertSame(80, $quote['discount_amount']);
        self::assertSame('HALFPRICE5', $quote['coupon_code']);
        self::assertSame(50, $quote['coupon_discount_percentage']);
        self::assertStringNotContainsStringIgnoringCase('upper(', $couponSql);
        self::assertTrue(Schema::hasIndex('coupons', 'coupons_code_unique'));

        $this->expectException(UniqueConstraintViolationException::class);
        Coupon::query()->forceCreate(['name_ar' => 'Copy', 'name_en' => 'Copy',
            'code' => 'HalfPrice5', 'balance' => 10, 'active' => true]);
    }

    public function test_upgrade_order_is_identified_by_its_purpose_not_its_note(): void
    {
        [$user, $course, $service] = $this->fixture(2000, 0);
        $base = $service->create($user, $this->input($course));
        self::assertSame('completed', $service->authorize($user, $base['id'])['status']);
        $baseOrder = Order::query()->where('checkout_request_key', 'course-checkout:'.$base['id'])->firstOrFail();
        self::assertNull($baseOrder->purpose);

        $action = app(CoursePlanUpgradeAction::class);
        $first = $action->execute($user->fresh(), $course, 'guided', 'upgrade-purpose-test-0001', 250, null);
        self::assertSame(Order::PURPOSE_COURSE_PLAN_UPGRADE, $first['order']->fresh()->purpose);

        // Support may annotate an order; that must not change what it is.
        DB::table('orders')->where('id', $first['order']->id)->update(['notes' => 'Edited by support']);
        $replay = $action->execute($user->fresh(), $course, 'guided', 'upgrade-purpose-test-0001', 250, null);
        self::assertTrue($replay['idempotent_replay']);
        self::assertSame((int) $first['order']->id, (int) $replay['order']->id);

        // A purchase order reusing the key is never mistaken for an upgrade.
        $this->creditPaid($user, 250);
        try {
            $action->execute($user->fresh(), $course, 'mentor', 'course-checkout:'.$base['id'], 250, null);
            self::fail('A purchase order key must not replay as an upgrade.');
        } catch (CourseCheckoutRejected $exception) {
            self::assertSame(CourseCheckoutRejected::CHECKOUT_IDEMPOTENCY_CONFLICT, $exception->reason);
        }

        $this->expectException(\LogicException::class);
        $first['order']->fresh()->forceFill(['purpose' => 'something_else'])->save();
    }

    public function test_exact_direct_funding_rounds_a_small_shortfall_up_to_the_minimum_cash_charge(): void
    {
        config(['kashier.minimum_course_funding_amount' => 20]);
        [$user, $course, $service] = $this->fixture(20, 200);
        $package = $this->storePackage(900);
        // 11.11 EGP less the default 10% direct discount = 10.00 EGP per 900 coins.
        $package->forceFill(['direct_enabled' => true, 'price' => '11.11'])->save();
        $quote = $service->create($user, array_replace($this->input($course), [
            'channel' => 'direct', 'funding_mode' => 'exact_shortfall',
        ]));
        self::assertSame(300, $quote['deficit']);
        self::assertSame(1800, $quote['selected_package']['coins']);
        self::assertSame(300, $quote['selected_package']['shortfall_coins']);
        self::assertEquals(20.0, $quote['selected_package']['direct_price']);
        self::assertSame(1500, $quote['remaining_purchased_balance']);

        $service->authorize($user, $quote['id']);
        $order = app(KashierCheckoutOrderService::class)->beginCheckout(
            $user, $package, 'minimum-course-funding-0001', 20.0, 1800, $quote['id']
        )['order'];
        self::assertSame(1800, $order->packageCoinAmount());
        self::assertSame('20.00', $order->final_amount);
        $service->bindFundingOrder($user, $quote['id'], $order);
        app(OrderLifecycleService::class)->approve($order, null, null, true);

        self::assertSame('completed', $service->resume($user, $quote['id'])['status']);
        // The course debited only its shortfall; the rest is ordinary paid credit.
        self::assertSame(1500, (int) $user->fresh()->wallet_purchased_coins);
        self::assertSame(120, (int) $user->fresh()->wallet_reward_coins);

        $pricing = app(PackageChannelPricingService::class);
        self::assertSame(5000, $pricing->courseFundingPayload($package->fresh()->forceFill(['direct_enabled' => true]), 5000)['coins']);
    }

    public function test_minimum_cash_charge_never_changes_store_package_funding(): void
    {
        config(['kashier.minimum_course_funding_amount' => 20]);
        [$user, $course, $service] = $this->fixture(0, 200);
        $package = $this->storePackage(350);
        $quote = $service->create($user, $this->input($course) + ['package_id' => $package->id]);
        self::assertSame(350, $quote['selected_package']['coins']);
        self::assertArrayNotHasKey('shortfall_coins', $quote['selected_package']);
        self::assertEquals(100.0, $quote['selected_package']['price']);
    }

    public function test_enrollment_writer_preserves_each_access_source_rule(): void
    {
        [$user, $course, $service] = $this->fixture(3000, 0);
        $writer = app(CourseEnrollmentWriter::class);

        // Wallet purchase: the paid plan and both order lineages.
        $base = $service->create($user, $this->input($course));
        $service->authorize($user, $base['id']);
        $enrollment = CourseEnrollment::query()->where('user_id', $user->id)->firstOrFail();
        $baseOrderId = (int) $enrollment->order_id;
        self::assertSame($baseOrderId, (int) $enrollment->access_plan_order_id);
        self::assertSame('basic', $enrollment->access_plan_snapshot['code']);

        // Upgrade: plan lineage only; AI usage is not reset.
        $usage = AiEntitlementUsage::query()->create(['enrollment_id' => $enrollment->id,
            'feature' => 'course_chat', 'used_requests' => 3, 'reserved_requests' => 0, 'used_tokens' => 0,
            'reserved_tokens' => 0, 'used_cost_usd' => 0, 'reserved_cost_usd' => 0]);
        $upgrade = $service->create($user, ['course_id' => $course->id, 'access_plan_code' => 'guided', 'mode' => 'upgrade', 'channel' => 'google']);
        $service->authorize($user, $upgrade['id']);
        $enrollment->refresh();
        self::assertSame($baseOrderId, (int) $enrollment->order_id);
        self::assertNotSame($baseOrderId, (int) $enrollment->access_plan_order_id);
        self::assertSame('guided', $enrollment->access_plan_snapshot['code']);
        self::assertTrue($usage->exists && AiEntitlementUsage::query()->whereKey($usage->id)->exists());
        $planOrderId = (int) $enrollment->access_plan_order_id;
        $grantedAt = $enrollment->access_granted_at->toIso8601String();

        // Approved non-wallet course order: learning order only, first grant time kept.
        $this->travel(5)->minutes();
        $manual = Order::query()->create(['user_id' => $user->id, 'course_id' => $course->id,
            'payment_method' => Order::PAYMENT_METHOD_ONLINE, 'amount' => 0, 'discount_amount' => 0,
            'final_amount' => 0, 'status' => Order::STATUS_PENDING, 'financial_status' => Order::FINANCIAL_PENDING]);
        app(OrderLifecycleService::class)->approve($manual);
        $enrollment->refresh();
        self::assertSame((int) $manual->id, (int) $enrollment->order_id);
        self::assertSame($planOrderId, (int) $enrollment->access_plan_order_id);
        self::assertSame('guided', $enrollment->access_plan_snapshot['code']);
        self::assertSame($grantedAt, $enrollment->access_granted_at->toIso8601String());

        // Course code: free access on the lowest (basic) plan, paid plan never carried over, AI rows kept.
        $codeOrder = Order::query()->create(['user_id' => $user->id, 'course_id' => $course->id,
            'payment_method' => Order::PAYMENT_METHOD_COURSE_CODE, 'amount' => 0, 'discount_amount' => 0,
            'final_amount' => 0, 'status' => Order::STATUS_APPROVED, 'financial_status' => Order::FINANCIAL_SETTLED,
            'approved_at' => now()]);
        $grant = DB::transaction(fn (): array => $writer->grantCourseCode((int) $user->id, (int) $course->id, $codeOrder));
        self::assertFalse($grant['created']);
        $enrollment->refresh();
        self::assertSame((int) $codeOrder->id, (int) $enrollment->order_id);
        self::assertSame((int) $codeOrder->id, (int) $enrollment->access_plan_order_id);
        self::assertSame('basic', $enrollment->access_plan_snapshot['code']);
        self::assertNotNull($enrollment->access_plan_id);
        self::assertTrue(AiEntitlementUsage::query()->whereKey($usage->id)->exists());

        // Wallet repurchase over an inactive row starts a fresh AI cycle.
        $enrollment->forceFill(['is_active' => false])->save();
        $repurchase = app(CoursePurchaseAction::class)->execute(
            $user->fresh(), $course, 'basic', 'writer-repurchase-test-0001', 400, null
        );
        $enrollment->refresh();
        self::assertTrue($enrollment->is_active);
        self::assertSame((int) $repurchase['order']->id, (int) $enrollment->order_id);
        self::assertSame((int) $repurchase['order']->id, (int) $enrollment->access_plan_order_id);
        self::assertSame('basic', $enrollment->access_plan_snapshot['code']);
        self::assertFalse(AiEntitlementUsage::query()->where('enrollment_id', $enrollment->id)->exists());
        self::assertSame(1, CourseEnrollment::query()->where('user_id', $user->id)->count());

        // A first course-code grant creates the row on the basic plan.
        $other = $this->user();
        $otherOrder = Order::query()->create(['user_id' => $other->id, 'course_id' => $course->id,
            'payment_method' => Order::PAYMENT_METHOD_COURSE_CODE, 'amount' => 0, 'discount_amount' => 0,
            'final_amount' => 0, 'status' => Order::STATUS_APPROVED, 'financial_status' => Order::FINANCIAL_SETTLED,
            'approved_at' => now()]);
        $created = DB::transaction(fn (): array => $writer->grantCourseCode((int) $other->id, (int) $course->id, $otherOrder));
        self::assertTrue($created['created']);
        self::assertSame('basic', $created['enrollment']->access_plan_snapshot['code']);
        self::assertTrue((bool) $created['enrollment']->is_active);
    }

    public function test_legacy_purchase_quote_uses_checkout_terms_and_matches_the_debit(): void
    {
        [$user, $course] = $this->fixture(1000, 0);
        $this->withoutMiddleware(WebsiteVisitorCount::class);
        $course->accessPlans()->where('code', 'basic')->update(['minimum_paid_coins' => 400]);
        Coupon::query()->forceCreate(['name_ar' => 'Discount', 'name_en' => 'Discount', 'code' => 'HALFPRICE', 'balance' => 50, 'active' => true]);
        // Earlier paid coins on this course lower the remaining paid floor;
        // the old inline quote ignored them and under-quoted the discount.
        $prior = app(WalletService::class)->debit((int) $user->id, 100, 'course_purchase', $this->key('prior-paid'), $course, [], 0);
        Order::query()->create(['user_id' => $user->id, 'course_id' => $course->id,
            'payment_method' => Order::PAYMENT_METHOD_WALLET_COINS, 'wallet_transaction_id' => $prior->id,
            'amount' => 100, 'discount_amount' => 0, 'final_amount' => 100, 'total_coins' => 100,
            'paid_coins' => 100, 'reward_coins' => 0, 'status' => Order::STATUS_APPROVED,
            'financial_status' => Order::FINANCIAL_SETTLED, 'approved_at' => now()]);

        $this->actingAs($user, 'api')->postJson('/api/v1/courses/purchase-quote', [
            'course_id' => $course->id, 'access_plan_code' => 'basic', 'coupon_code' => 'halfprice',
        ])->assertOk()
            ->assertJsonPath('data.course_revision', 1)
            ->assertJsonPath('data.access_plan_code', 'basic')
            ->assertJsonPath('data.original_price', 400)
            ->assertJsonPath('data.discount_amount', 80)
            ->assertJsonPath('data.final_price', 320)
            ->assertJsonPath('data.coupon.code', 'HALFPRICE')
            ->assertJsonPath('data.coupon.discount_percentage', 50);

        $this->postJson('/api/v1/courses/purchase-quote', [
            'course_id' => $course->id, 'access_plan_code' => 'basic', 'expected_course_revision' => 9,
        ])->assertStatus(409)->assertJsonPath('code', 'course_terms_changed');

        $this->postJson('/api/v1/courses/authorize', [
            'course_id' => $course->id, 'access_plan_code' => 'basic', 'coupon_code' => 'HALFPRICE',
            'expected_price' => 320, 'idempotency_key' => 'legacy-quote-parity-0001',
        ])->assertOk()->assertJsonPath('data.amount_deducted', 320)->assertJsonPath('data.discount_amount', 80);

        $this->postJson('/api/v1/courses/purchase-quote', [
            'course_id' => $course->id, 'access_plan_code' => 'basic',
        ])->assertStatus(409)->assertJsonPath('code', 'course_access_changed');
    }

    private function input(Course $course): array
    {
        return ['course_id' => $course->id, 'access_plan_code' => 'basic', 'mode' => 'purchase', 'channel' => 'google'];
    }

    private function storePackage(int $coins): Package
    {
        return Package::query()->create(['name_ar' => 'Funding', 'name_en' => 'Funding', 'coins' => $coins,
            'price' => 100, 'is_active' => true, 'google_enabled' => true, 'google_product_id' => 'rokn.test.'.$this->key('package')]);
    }

    private function fund(User $user, Package $package, string $provider = 'google'): StorePurchase
    {
        $order = Order::query()->create(['user_id' => $user->id, 'package_id' => $package->id, 'package_coins' => $package->coins,
            'payment_method' => $provider === 'apple' ? Order::PAYMENT_METHOD_APP_STORE : Order::PAYMENT_METHOD_GOOGLE_PLAY,
            'amount' => 100, 'final_amount' => 100,
            'status' => Order::STATUS_APPROVED, 'financial_status' => Order::FINANCIAL_SETTLED, 'approved_at' => now()]);
        $credit = app(WalletService::class)->credit($user->id, $package->coins, 'package_purchase', $this->key('fund'), $order, [], WalletTransaction::BUCKET_PAID);
        app(FinancialProvenanceService::class)->recordPaidPackageCredit($order, $credit);

        return StorePurchase::query()->create(['public_id' => (string) Str::uuid(), 'user_id' => $user->id,
            'package_id' => $package->id, 'order_id' => $order->id, 'provider' => $provider,
            'product_id' => $provider === 'apple' ? $package->apple_product_id : $package->google_product_id,
            'external_transaction_id' => $this->key('transaction'), 'purchase_token_hash' => hash('sha256', $this->key('token')), 'purchase_token' => $this->key('encrypted'),
            'environment' => 'test', 'status' => 'credited', 'verified_at' => now(),
            'provider_payload' => $provider === 'apple' ? ['purchase_date' => now()->addSecond()->getTimestampMs()]
                : ['purchase_completed_at' => now()->addSecond()->toIso8601String()]]);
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
            'marketing_notifications_enabled' => true,
            'wallet_coins' => 0,
            'wallet_purchased_coins' => 0,
            'wallet_reward_coins' => 0,
        ]);
    }

    private function course(bool $withSection): Course
    {
        $course = Course::query()->forceCreate([
            ...(Schema::hasColumn('courses', 'tenant_id') ? ['tenant_id' => 1] : []),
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
                'code' => 'basic', 'name_ar' => 'Basic', 'price_coins' => 400,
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
                'code' => 'guided', 'name_ar' => 'Guided', 'price_coins' => 650,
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
                'code' => 'mentor', 'name_ar' => 'Mentor', 'price_coins' => 900,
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
            $course->accessPlans()->create($definition);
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
