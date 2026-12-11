<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\StorePurchaseProviderGateway;
use App\Data\VerifiedStorePurchase;
use App\Events\CourseCompleted;
use App\Exceptions\CourseCheckoutRejected;
use App\Filament\Resources\OrderResource\Pages\ViewOrder;
use App\Http\Middleware\AppFrontNameSpace;
use App\Jobs\DeliverOutboxEvent;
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
use App\Models\WebhookEndpoint;
use App\Services\AdminCourseLifecycleService;
use App\Services\AdminCourseReportService;
use App\Services\CourseAccessPlanService;
use App\Services\CourseCheckoutService;
use App\Services\CourseEnrollmentWriter;
use App\Services\CourseEntitlementService;
use App\Services\CoursePlanUpgradeEligibilityService;
use App\Services\FinancialProvenanceService;
use App\Services\KashierOrderSettlementService;
use App\Services\OrderLifecycleService;
use App\Services\PackageChannelPricingService;
use App\Services\ProductEventService;
use App\Services\StoreBillingAccountIdentity;
use App\Services\WalletService;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\RecordsRowLocks;
use Tests\TestCase;

final class CourseCheckoutServiceTest extends TestCase
{
    use RecordsRowLocks;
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
        Setting::query()->create(['max_course_promotion_percent' => 20]);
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
        $quote = app(CourseCheckoutService::class)->create($user, $this->input($course))['id'];
        $this->actingAs($user, 'api');
        $uri = '/api/v1/course-checkouts/'.$quote;
        $state = 'quoted';
        foreach ([[$next, true], [$first, false], ['resume', false], [$next, false]] as [$action, $frozen]) {
            config(['operations.disaster_recovery_mode' => $frozen]);
            Http::fake(['*' => Http::response([], 503)]);
            $response = $this->postJson($uri.'/'.$action);
            if ($frozen) {
                $response->assertServiceUnavailable();
            } else {
                if ($state === 'quoted') {
                    $state = $action === 'authorize' ? 'pending_payment' : 'cancelled';
                }
                $response->assertOk()->assertJsonPath('data.status', $state);
            }
            $receipt = $this->getJson($uri)->assertOk()->assertJsonPath('data.status', $state);
            $issued = $state === 'pending_payment';
            $receipt->assertJsonPath('data.purchase', null);
            self::assertSame(0, CourseEnrollment::query()->where('course_id', $course->id)->count());
            self::assertSame((int) $issued, Order::query()->where('course_id', $course->id)->count());
            self::assertSame(500, (int) $user->fresh()->wallet_purchased_coins);
            self::assertSame(200, (int) $user->fresh()->wallet_reward_coins);
        }
    }

    public function test_read_only_status_does_not_authorize_or_spend(): void
    {
        [$user, $course, $service] = $this->fixture(500, 200);
        $quote = $service->create($user, $this->input($course));
        self::assertSame('quoted', $quote['status']);
        self::assertSame(80, $quote['allocation']['reward_coins']);
        self::assertSame(0, $quote['allocation']['paid_coins']);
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

    public function test_exit_offer_caps_the_benefit_at_the_remaining_egp_discount(): void
    {
        [$user, $course] = $this->fixture(380, 60);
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

    public function test_exit_offer_omits_courses_with_no_remaining_reward_discount(): void
    {
        $this->exitTask(50);
        foreach ([[0, 80], [400, 80], [0, 0]] as [$paid, $reward]) {
            [$user, $course] = $this->fixture($paid, $reward);
            if ($paid === 0 && $reward === 0) {
                Setting::firstOrFail()->update(['reward_discount_percent' => 0]);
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
        $payment = $service->authorize($user, $quote['id'])['payment'];
        $order = Order::where('order_ref', $payment['order_ref'])->sole();
        app(KashierOrderSettlementService::class)->fulfillOrder($order, 'owned-course', [
            'merchantOrderId' => $order->order_ref, 'currency' => 'EGP', 'amount' => $order->final_amount,
        ]);
        self::assertTrue(CourseEnrollment::where('user_id', $user->id)->where('course_id', $course->id)->exists());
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
        $this->withoutMiddleware([AppFrontNameSpace::class]);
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
        $base = $service->create($user, $this->input($course));
        $this->capture($user, $base['id']);
        $course->accessPlans()->where('code', 'guided')->update(['price_egp' => null]);
        $before = [(int) $user->fresh()->wallet_coins, WalletTransaction::query()->count(), Order::query()->count()];
        $this->actingAs($user, 'api')->getJson('/api/v1/courses/'.$course->id.'/full-track-upgrade')
            ->assertOk()->assertJsonPath('data.upgrade_available', true)
            ->assertJsonPath('data.available_plan_codes', ['mentor'])
            ->assertJsonPath('data.target_plan_code', 'mentor')
            ->assertJsonMissingPath('data.recommended_packages');
        self::assertSame($before, [(int) $user->fresh()->wallet_coins, WalletTransaction::query()->count(), Order::query()->count()]);
    }

    public function test_chat_upgrade_depends_on_messages_and_spend_even_after_the_token_estimate_is_exceeded(): void
    {
        [$user, $course, $service] = $this->fixture(2000, 500);
        $base = $service->create($user, $this->input($course));
        $this->capture($user, $base['id']);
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
        $guided = $service->create($user, array_replace($this->input($course), ['access_plan_code' => 'guided']));
        $this->capture($user, $guided['id']);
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
            'mode' => 'upgrade', 'channel' => 'direct', 'required_feature' => 'chat']);
        self::assertSame(['reward_coins' => 0, 'paid_coins' => 0], $upgrade['allocation']);
        self::assertSame('completed', $this->capture($user, $upgrade['id'])['status']);
        self::assertSame($rewardBalance, (int) $user->fresh()->wallet_reward_coins);
        self::assertSame(25, (int) $usage->fresh()->used_requests);
        $this->getJson('/api/v1/courses/'.$course->id.'/full-track-upgrade?required_feature=chat')
            ->assertOk()->assertJsonPath('data.upgrade_available', false)
            ->assertJsonPath('data.available_plan_codes', []);
    }

    public function test_project_discussion_offer_preserves_usage_from_an_older_larger_allowance(): void
    {
        [$user, $course, $service] = $this->fixture(2000, 500);
        $course->accessPlans()->where('code', 'guided')->update([
            'project_feedback_level' => 'enhanced', 'project_followup_message_limit' => 30,
            'project_followup_token_budget' => 12000, 'project_followup_budget_usd' => .30,
            'project_followup_reserve_usd' => .025,
        ]);
        $guided = $service->create($user, array_replace($this->input($course), ['access_plan_code' => 'guided']));
        $this->capture($user, $guided['id']);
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
        $guided = $service->create($user, array_replace($this->input($course), ['access_plan_code' => 'guided']));
        $this->capture($user, $guided['id']);
        $this->actingAs($user, 'api');
        $url = '/api/v1/courses/'.$course->id.'/details';
        $first = $this->getJson($url)->assertOk()->json('data.chat_entitlement_revision');
        self::assertIsString($first);
        $course->accessPlans()->where('code', 'guided')->update(['chat_message_limit' => 10]);
        self::assertSame($first, $this->getJson($url)->assertOk()->json('data.chat_entitlement_revision'));
        $upgrade = $service->create($user, ['course_id' => $course->id, 'access_plan_code' => 'mentor',
            'mode' => 'upgrade', 'channel' => 'direct', 'required_feature' => 'chat']);
        $this->capture($user, $upgrade['id']);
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
        $base = $service->create($user, $this->input($course));
        $this->capture($user, $base['id']);
        $before = (int) $user->fresh()->wallet_coins;
        $course->accessPlans()->where('code', 'guided')->update(['chat_enabled' => false]);
        $this->actingAs($user, 'api')->postJson('/api/v1/course-checkouts', [
            'course_id' => $course->id, 'access_plan_code' => 'guided', 'mode' => 'upgrade',
            'channel' => 'direct', 'required_feature' => 'chat',
        ])->assertStatus(409)->assertJsonPath('code', 'checkout_feature_unavailable');
        self::assertSame($before, (int) $user->fresh()->wallet_coins);
        self::assertSame('basic', CourseEnrollment::query()->where('user_id', $user->id)->firstOrFail()->access_plan_snapshot['code']);
        $valid = $service->create($user, ['course_id' => $course->id, 'access_plan_code' => 'mentor',
            'mode' => 'upgrade', 'channel' => 'direct', 'required_feature' => 'chat']);
        self::assertSame('chat', $valid['required_feature']);
        self::assertSame('completed', $this->capture($user, $valid['id'])['status']);
    }

    public function test_certificate_upgrade_only_offers_eligible_plans_and_rechecks_before_charging(): void
    {
        [$user, $course, $service] = $this->fixture(2000, 500);
        $course->accessPlans()->where('code', 'basic')->update(['certificate_enabled' => false]);
        $base = $service->create($user, $this->input($course));
        $this->capture($user, $base['id']);
        $course->accessPlans()->where('code', 'guided')->update(['certificate_enabled' => false]);
        $course->accessPlans()->where('code', 'mentor')->update(['certificate_enabled' => true]);
        $this->actingAs($user, 'api')->getJson('/api/v1/courses/'.$course->id.'/full-track-upgrade?required_feature=certificate')
            ->assertOk()->assertJsonPath('data.available_plan_codes', ['mentor']);
        $details = '/api/v1/courses/'.$course->id.'/details';
        $this->getJson($details)->assertOk()
            ->assertJsonPath('data.certificate_included', false)
            ->assertJsonPath('data.certificate_upgrade_available', true);
        $learning = '/api/v1/learning/courses?include_earned_certificates=1&course_id='.$course->id;
        $this->getJson($learning)->assertOk()->assertJsonPath('data.items.0.certificate_upgrade_available', true);
        $input = ['course_id' => $course->id, 'mode' => 'upgrade', 'channel' => 'direct', 'required_feature' => 'certificate'];
        $this->postJson('/api/v1/course-checkouts', ['channel' => 'direct'] + $input + ['access_plan_code' => 'guided'])
            ->assertStatus(409)->assertJsonPath('code', 'checkout_feature_unavailable');
        $quote = $service->create($user, $input + ['access_plan_code' => 'mentor']);
        $balance = $user->fresh()->wallet_coins;
        $course->accessPlans()->where('code', 'mentor')->update(['certificate_enabled' => false]);
        $this->getJson($details)->assertOk()->assertJsonPath('data.certificate_upgrade_available', false);
        $this->getJson($learning)->assertOk()->assertJsonPath('data.items.0.certificate_upgrade_available', false);
        self::assertSame('reconfirm_required', $service->authorize($user, $quote['id'])['status']);
        self::assertSame($balance, $user->fresh()->wallet_coins);
    }

    #[DataProvider('featureCheckoutModes')]
    public function test_purchase_and_upgrade_recheck_the_requested_feature_before_issuing_an_order(string $mode, string $feature, array $disabled): void
    {
        [$user, $course, $service] = $this->fixture(2000, 500);
        if ($mode === 'upgrade') {
            $base = $service->create($user, $this->input($course));
            $this->capture($user, $base['id']);
        }
        $input = ['course_id' => $course->id, 'access_plan_code' => 'mentor',
            'mode' => $mode, 'channel' => 'direct', 'required_feature' => $feature];
        $this->actingAs($user, 'api');
        $quote = $this->postJson('/api/v1/course-checkouts', $input)->assertSuccessful();
        $id = $quote->json('data.id');
        self::assertSame($feature, $quote->json('data.required_feature'));
        $orders = Order::query()->count();
        $balance = (int) $user->fresh()->wallet_reward_coins;
        $course->accessPlans()->where('code', 'mentor')->update($disabled);

        $this->postJson('/api/v1/course-checkouts', $input)->assertStatus(409)
            ->assertJsonPath('code', 'checkout_feature_unavailable');
        self::assertSame('reconfirm_required', $service->authorize($user, $id)['status']);
        self::assertSame($orders, Order::query()->count());
        self::assertSame($balance, (int) $user->fresh()->wallet_reward_coins);
    }

    public static function featureCheckoutModes(): iterable
    {
        foreach (['purchase', 'upgrade'] as $mode) {
            foreach ([
                'certificate' => ['certificate_enabled' => false],
                'chat' => ['chat_message_limit' => 0],
                'project_submission' => ['projects_enabled' => false],
                'project_discussion' => ['project_followup_message_limit' => 0],
            ] as $feature => $disabled) {
                yield "$mode $feature" => [$mode, $feature, $disabled];
            }
        }
    }

    public function test_required_feature_is_rechecked_before_authorization(): void
    {
        [$user, $course, $service] = $this->fixture(2000, 500);
        $base = $service->create($user, $this->input($course));
        $this->capture($user, $base['id']);
        $quote = $service->create($user, ['course_id' => $course->id, 'access_plan_code' => 'guided',
            'mode' => 'upgrade', 'channel' => 'direct', 'required_feature' => 'chat']);
        $before = (int) $user->fresh()->wallet_coins;
        $course->accessPlans()->where('code', 'guided')->update(['chat_enabled' => false]);
        self::assertSame('reconfirm_required', $service->authorize($user, $quote['id'])['status']);
        self::assertSame($before, (int) $user->fresh()->wallet_coins);
    }

    public function test_authorization_and_resume_are_idempotent_and_use_existing_ledger(): void
    {
        [$user, $course, $service] = $this->fixture(500, 200);
        $quote = $service->create($user, $this->input($course));
        $first = $this->capture($user, $quote['id']);
        self::assertSame('completed', $first['status'], json_encode($first));
        $again = $service->resume($user, $quote['id']);
        self::assertSame($first['purchase']['order_id'], $again['purchase']['order_id']);
        self::assertSame(1, Order::query()->where('course_id', $course->id)->count());
        self::assertSame(500, (int) $user->fresh()->wallet_purchased_coins);
        self::assertSame(120, (int) $user->fresh()->wallet_reward_coins);
    }

    public function test_latest_receipt_confirms_only_a_current_financially_effective_enrollment(): void
    {
        [$user, $course, $service] = $this->fixture(500, 200);
        $quote = $service->create($user, array_replace($this->input($course), ['channel' => 'direct']));
        $completed = $this->capture($user, $quote['id']);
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

    public function test_cash_checkout_ignores_package_binding_and_only_redeems_earned_coins(): void
    {
        [$user, $course] = $this->fixture(20, 30);
        $package = $this->storePackage(900);
        Setting::firstOrFail()->update(['reward_coin_piastres' => 10, 'reward_discount_percent' => 20]);
        foreach (['basic' => 40, 'guided' => 65] as $code => $price) {
            $course->accessPlans()->where('code', $code)->update(['price_egp' => $price]);
            $input = ['channel' => 'direct', 'access_plan_code' => $code] + $this->input($course);
            foreach ([$input, $input + ['package_id' => $package->id]] as $payload) {
                $quote = $this->actingAs($user, 'api')->postJson('/api/v1/course-checkouts', $payload)->assertOk();
                $quote->assertJsonMissingPath('data.selected_package')
                    ->assertJsonMissingPath('data.recommended_packages')
                    ->assertJsonPath('data.allocation.reward_coins', 30)
                    ->assertJsonPath('data.final_price', $price * 100 - 300);
                $this->getJson('/api/v1/course-checkouts/'.$quote->json('data.id'))->assertOk()
                    ->assertJsonPath('data.final_price', $price * 100 - 300);
            }
        }
        self::assertSame(20, (int) $user->fresh()->wallet_purchased_coins);
    }

    public function test_price_changes_require_fresh_consent_before_issuing_the_order_and_preserve_the_issued_amount(): void
    {
        [$user, $course, $service] = $this->fixture(0, 200);
        $quote = $service->create($user, $this->input($course));
        $course->accessPlans()->where('code', 'basic')->update(['price_egp' => '75.00']);
        self::assertSame('reconfirm_required', $service->authorize($user, $quote['id'])['status']);
        self::assertSame(0, Order::where('course_id', $course->id)->count());
        $current = $service->create($user, $this->input($course));
        $payment = $service->authorize($user, $current['id'])['payment'];
        $course->accessPlans()->where('code', 'basic')->update(['price_egp' => '80.00']);
        $this->capture($user, $current['id']);
        self::assertSame('60.00', Order::byOrderRef($payment['order_ref'])->sole()->final_amount);
    }

    public function test_upgrade_charges_the_egp_difference_without_spending_wallet_coins(): void
    {
        [$user, $course, $service] = $this->fixture(1000, 500);
        $quote = $service->create($user, $this->input($course));
        $this->capture($user, $quote['id']);
        $upgrade = $service->create($user, ['mode' => 'upgrade', 'access_plan_code' => 'guided'] + $this->input($course));
        self::assertSame(2500, $upgrade['final_price']);
        self::assertSame(['reward_coins' => 0, 'paid_coins' => 0], $upgrade['allocation']);
        self::assertSame('completed', $this->capture($user, $upgrade['id'])['status']);
        self::assertSame(420, (int) $user->fresh()->wallet_reward_coins);
        self::assertSame(1000, (int) $user->fresh()->wallet_purchased_coins);
    }

    public function test_free_code_grant_can_buy_plus_then_upgrade_to_pro_without_reward_spend(): void
    {
        [$user, $course, $service] = $this->fixture(1500, 500);
        $course->accessPlans()->where('code', 'guided')->update(['minimum_paid_coins' => 520]);
        $course->accessPlans()->where('code', 'mentor')->update(['minimum_paid_coins' => 720]);
        $grantOrder = $this->basicGrantReceipt($user, $course);
        $grant = DB::transaction(fn (): array => app(CourseEnrollmentWriter::class)
            ->grantCourseCode((int) $user->id, (int) $course->id, $grantOrder));
        $enrollment = $grant['enrollment'];
        self::assertSame(['guided', 'mentor'], app(CoursePlanUpgradeEligibilityService::class)
            ->availablePlans($course, $enrollment)->pluck('code')->all());

        foreach (['guided' => 6500, 'mentor' => 2500] as $code => $price) {
            $quote = $service->create($user->fresh(), ['course_id' => $course->id,
                'access_plan_code' => $code, 'mode' => 'upgrade', 'channel' => 'google']);
            self::assertSame($price, $quote['final_price']);
            self::assertSame(['reward_coins' => 0, 'paid_coins' => 0], $quote['allocation']);
            self::assertSame('completed', $this->capture($user, $quote['id'])['status']);
            self::assertSame('completed', $this->capture($user, $quote['id'])['status']);
        }
        self::assertSame(1500, (int) $user->fresh()->wallet_purchased_coins);
        self::assertSame(500, (int) $user->fresh()->wallet_reward_coins);
        self::assertSame('mentor', $enrollment->fresh()->access_plan_snapshot['code']);
        self::assertSame((int) $grantOrder->id, (int) $enrollment->fresh()->order_id);
    }

    public function test_course_redemption_cannot_be_stacked_with_a_coupon(): void
    {
        [$user, $course, $service] = $this->fixture(1000, 0);
        try {
            $service->create($user, ['coupon_code' => 'HALFPRICE'] + $this->input($course));
            self::fail('A course payment cannot be combined with a coupon');
        } catch (CourseCheckoutRejected $exception) {
            self::assertSame(CourseCheckoutRejected::COUPON_NOT_APPLICABLE, $exception->reason);
        }
        $this->actingAs($user, 'api')->postJson('/api/v1/course-checkouts', ['coupon_code' => 'HALFPRICE'] + $this->input($course))
            ->assertConflict()->assertJsonPath('code', CourseCheckoutRejected::COUPON_NOT_APPLICABLE);
        self::assertSame(0, Order::where('course_id', $course->id)->count());
    }

    public static function publicationRevisionCases(): array
    {
        return ['explicit publication' => [1], 'legacy null' => [null], 'legacy zero' => [0]];
    }

    #[DataProvider('publicationRevisionCases')]
    public function test_archiving_a_course_preserves_owned_reads_and_an_authorized_upgrade(?int $publishedRevision): void
    {
        [$user, $course, $service] = $this->fixture(1000, 200);
        $course->forceFill(['authoring_version' => 1, 'last_published_authoring_version' => $publishedRevision])->save();
        $base = $service->create($user, $this->input($course));
        self::assertSame('completed', $this->capture($user, $base['id'])['status']);
        $upgrade = $service->create($user, [
            'course_id' => $course->id, 'access_plan_code' => 'guided',
            'mode' => 'upgrade', 'channel' => 'direct',
        ]);
        $before = app(WalletService::class)->balances($user->fresh());
        $archived = app(AdminCourseLifecycleService::class)->archive($course, 1);
        self::assertTrue($archived['unlisted']);
        self::assertSame(1, (int) $course->fresh()->last_published_authoring_version);
        self::assertFalse($course->fresh()->isAvailableForNewPurchase());
        self::assertTrue($course->fresh()->isPublishedForLearning());
        $this->actingAs($user, 'api')->getJson('/api/v1/courses/'.$course->id.'/details')->assertOk();
        $this->getJson('/api/v1/courses/'.$course->id.'/full-track-upgrade?target_plan_code=guided')->assertOk();
        self::assertSame(2500, $upgrade['final_price']);
        self::assertSame(['reward_coins' => 0, 'paid_coins' => 0], $upgrade['allocation']);
        $completed = $this->capture($user, $upgrade['id']);
        self::assertSame('completed', $completed['status'], json_encode($completed));
        self::assertSame($completed['purchase']['order_id'], $service->resume($user, $upgrade['id'])['purchase']['order_id']);
        $after = app(WalletService::class)->balances($user->fresh());
        self::assertSame($before['paid'], $after['paid']);
        self::assertSame($before['reward'], $after['reward']);
        self::assertSame(2, Order::query()->where('course_id', $course->id)->count());
        self::assertSame('guided', CourseEnrollment::query()->where('user_id', $user->id)->firstOrFail()->access_plan_snapshot['code']);
    }

    public function test_hidden_course_allows_a_fresh_owned_upgrade_but_no_new_subscription(): void
    {
        [$owner, $course, $service] = $this->fixture(1000, 200);
        $base = $service->create($owner, $this->input($course));
        $this->capture($owner, $base['id']);
        $course->forceFill(['is_catalog_visible' => false])->save();
        $upgrade = $service->create($owner, [
            'course_id' => $course->id, 'access_plan_code' => 'guided',
            'mode' => 'upgrade', 'channel' => 'direct',
        ]);
        self::assertSame('completed', $this->capture($owner, $upgrade['id'])['status']);
        $other = $this->user();
        $this->creditPaid($other, 1000);
        $before = app(WalletService::class)->balances($other->fresh());
        $this->actingAs($other, 'api')->postJson('/api/v1/course-checkouts', ['channel' => 'direct'] + $this->input($course))
            ->assertStatus(409)->assertJsonPath('code', 'course_not_available');
        $this->postJson('/api/v1/course-checkouts', [
            'course_id' => $course->id, 'access_plan_code' => 'guided',
            'mode' => 'upgrade', 'channel' => 'direct',
        ])->assertStatus(409)->assertJsonPath('code', 'course_access_required');
        self::assertSame($before, app(WalletService::class)->balances($other->fresh()));
        self::assertFalse(CourseEnrollment::query()->where('user_id', $other->id)->exists());
        self::assertFalse(CourseCheckout::query()->where('user_id', $other->id)->exists());
    }

    public function test_a_draft_is_not_made_upgradeable_by_an_existing_enrollment(): void
    {
        [$user, $course, $service] = $this->fixture(1000, 200);
        $base = $service->create($user, $this->input($course));
        $this->capture($user, $base['id']);
        $course->forceFill(['is_coming_soon' => true])->save();
        // forceCreate does not hydrate database defaults. Use the persisted
        // editor version, as a real archive form does, not a null cast to zero.
        $course->refresh();
        app(AdminCourseLifecycleService::class)->archive($course, (int) $course->authoring_version);
        self::assertSame(0, (int) $course->fresh()->last_published_authoring_version);
        $before = app(WalletService::class)->balances($user->fresh());
        $this->actingAs($user, 'api')->postJson('/api/v1/course-checkouts', [
            'course_id' => $course->id, 'access_plan_code' => 'guided',
            'mode' => 'upgrade', 'channel' => 'direct',
        ])->assertStatus(409)->assertJsonPath('code', 'course_not_available');
        self::assertSame($before, app(WalletService::class)->balances($user->fresh()));
        self::assertSame(1, Order::query()->where('course_id', $course->id)->count());
    }


    private function capture(User $user, string $checkoutId): array
    {
        $service = app(CourseCheckoutService::class);
        $checkout = $service->authorize($user, $checkoutId);
        if ($checkout['status'] === 'pending_payment') {
            $order = Order::byOrderRef($checkout['payment']['order_ref'])->sole();
            app(KashierOrderSettlementService::class)->fulfillOrder($order, 'capture-'.$order->id, [
                'merchantOrderId' => $order->order_ref, 'currency' => 'EGP', 'amount' => $order->final_amount,
            ]);
        }

        return $service->resume($user, $checkoutId);
    }

    private function basicGrantReceipt(User $user, Course $course): Order
    {
        $plan = $course->accessPlans()->where('code', 'basic')->sole();
        return Order::query()->create(['user_id' => $user->id, 'course_id' => $course->id,
            'access_plan_id' => $plan->id, 'access_plan_snapshot' => app(CourseAccessPlanService::class)->snapshot($plan),
            'payment_method' => Order::PAYMENT_METHOD_COURSE_CODE, 'amount' => 0, 'discount_amount' => 0,
            'final_amount' => 0, 'status' => Order::STATUS_APPROVED, 'financial_status' => Order::FINANCIAL_SETTLED,
            'approved_at' => now()]);
    }

    private function fixture(int $paid, int $reward): array
    {
        $user = $this->user();
        $course = $this->course(true);
        $this->plans($course);
        Setting::firstOrFail()->update(['reward_coin_piastres' => 10, 'reward_discount_percent' => 20]);
        if ($paid > 0) {
            $this->creditPaid($user, $paid);
        }
        if ($reward > 0) {
            $this->creditReward($user, $reward);
        }

        return [$user->fresh(), $course, app(CourseCheckoutService::class)];
    }

    public function test_direct_course_quote_uses_egp_and_earned_coins_and_never_selects_a_package(): void
    {
        [$user, $course] = $this->fixture(20, 200);
        $course->accessPlans()->where('code', 'basic')->update(['price_egp' => '50.00']);
        Setting::firstOrFail()->update(['reward_coin_piastres' => 10, 'reward_discount_percent' => 20]);
        $input = array_replace($this->input($course), ['channel' => 'direct']);
        $this->actingAs($user, 'api')->postJson('/api/v1/course-checkouts', $input + ['funding_mode' => 'package'])
            ->assertUnprocessable()->assertJsonValidationErrors('funding_mode');
        $quote = $this->actingAs($user, 'api')->postJson('/api/v1/course-checkouts', $input)->assertOk();
        $quote->assertJsonPath('data.funding_mode', 'course_payment')
            ->assertJsonPath('data.allocation.reward_coins', 100)
            ->assertJsonPath('data.final_price', 4000)
            ->assertJsonMissingPath('data.selected_package');
    }

    public function test_course_order_reserves_one_decimal_price_on_repeated_authorization(): void
    {
        \Illuminate\Support\Facades\Http::fake();
        [$user, $course, $checkouts] = $this->fixture(0, 150);
        $course->accessPlans()->where('code', 'basic')->update(['price_egp' => '149.99']);
        $quote = $checkouts->create($user, ['channel' => 'direct'] + $this->input($course));
        $first = $checkouts->authorize($user, $quote['id']);
        $again = $checkouts->authorize($user, $quote['id']);
        self::assertSame($first['payment']['order_ref'], $again['payment']['order_ref']);
        $order = Order::query()->where('user_id', $user->id)->sole();
        self::assertSame('149.99', $order->amount);
        self::assertSame('15.00', $order->discount_amount);
        self::assertSame('134.99', $order->final_amount);
        self::assertSame(0, CourseEnrollment::query()->count());
        self::assertSame(150, app(WalletService::class)->balances($user)['reward']);
        \Illuminate\Support\Facades\Http::assertNothingSent();
    }

    public function test_course_capture_replay_grants_the_purchased_tier_and_spends_rewards_once(): void
    {
        [$user, $course, $checkouts] = $this->fixture(0, 200);
        $course->accessPlans()->where('code', 'basic')->update(['price_egp' => '50.00']);
        Setting::firstOrFail()->update(['reward_coin_piastres' => 10, 'reward_discount_percent' => 20]);
        $quote = $checkouts->create($user, array_replace($this->input($course), ['channel' => 'direct', 'funding_mode' => 'course_payment']));
        $pending = $checkouts->authorize($user, $quote['id']);
        $order = Order::where('user_id', $user->id)->where('payment_method', Order::PAYMENT_METHOD_KASHIER)->sole();
        self::assertNull($pending['purchase']);
        self::assertNull($order->package_id);
        self::assertSame('40.00', $order->final_amount);
        $provider = ['merchantOrderId' => $order->order_ref, 'currency' => 'EGP', 'amount' => '40.00'];
        foreach (['return', 'webhook'] as $source) {
            app(KashierOrderSettlementService::class)->fulfillOrder($order, 'course-test-transaction', $provider);
        }
        $native = \Lunar\Models\Order::query()->findOrFail($order->id);
        self::assertSame(4000, $native->digitalLines()->sole()->total->value);
        self::assertSame(4000, $native->captures()->sole()->amount->value);
        $this->assertDatabaseCount('bills', 1);
        self::assertSame(1, WalletTransaction::where('user_id', $user->id)->where('direction', 'debit')->count());
        self::assertSame(100, app(WalletService::class)->balances($user)['reward']);
        $sales = Order::whereKey($order->id)->get();
        $ledger = app(\App\Services\CourseFinancialLedgerReportService::class)->allocationsForOrders($sales);
        self::assertSame(100, $ledger[$order->id]['reward_coins']);
        $cash = app(\App\Services\CourseCashAttributionService::class);
        $report = $cash->forOrders($sales, $cash->allocationsFor($sales), $ledger);
        self::assertSame(40.0, $report['cash_gross_egp']);
        self::assertSame(40.0, $report['cash_pending_settlement_egp']);
        self::assertSame('completed', $checkouts->resume($user, $quote['id'])['status']);
        self::assertEquals($order->id, CourseEnrollment::where('user_id', $user->id)->sole()->access_plan_order_id);

        $course->accessPlans()->where('code', 'guided')->update(['price_egp' => '80.00']);
        $upgrade = $checkouts->create($user, ['course_id' => $course->id, 'access_plan_code' => 'guided',
            'mode' => 'upgrade', 'channel' => 'direct', 'funding_mode' => 'course_payment']);
        self::assertSame(3000, $upgrade['final_price']);
        self::assertSame(0, $upgrade['allocation']['reward_coins']);
        $checkouts->authorize($user, $upgrade['id']);
        $upgradeOrder = Order::where('parent_order_id', $order->id)->sole();
        app(KashierOrderSettlementService::class)->fulfillOrder($upgradeOrder, 'course-upgrade-test', [
            'merchantOrderId' => $upgradeOrder->order_ref, 'currency' => 'EGP', 'amount' => '30.00',
        ]);
        $enrollment = CourseEnrollment::where('user_id', $user->id)->sole();
        self::assertEquals($order->id, $enrollment->order_id);
        self::assertEquals($upgradeOrder->id, $enrollment->access_plan_order_id);
    }

    public static function courseCaptureDeliveries(): iterable
    {
        $sources = ['app return', 'Kashier webhook', 'browser callback'];
        foreach ($sources as $first) {
            foreach ($sources as $retry) {
                yield "$first then $retry" => [$first, $retry];
            }
        }
    }

    #[DataProvider('courseCaptureDeliveries')]
    public function test_purchase_and_upgrade_are_settled_once_across_capture_delivery_orders(string $first, string $retry): void
    {
        [$user, $course] = $this->fixture(20, 200);
        $course->accessPlans()->where('code', 'basic')->update(['price_egp' => '50.00']);
        $course->accessPlans()->where('code', 'guided')->update(['price_egp' => '80.00']);
        config([
            'kashier.mode' => 'test',
            'kashier.test.api_key' => 'checkout-sequence-test-key',
            'kashier.test.secret_key' => 'checkout-sequence-test-secret',
            'kashier.test.mid' => 'checkout-sequence-test-merchant',
        ]);

        $captures = [];
        Http::preventStrayRequests();
        Http::fake(['https://test-api.kashier.io/payments/orders/*' => function ($request) use (&$captures) {
            $reference = basename((string) parse_url($request->url(), PHP_URL_PATH));

            return Http::response(['response' => $captures[$reference] ?? ['status' => 'PENDING']]);
        }]);

        $this->actingAs($user, 'api');
        $purchaseOrderId = null;
        $purchaseBrowserParams = [];
        $rewardBalance = 200;
        $stages = [
            // The 50 EGP purchase uses 100 earned coins worth 10 EGP.
            ['mode' => 'purchase', 'plan' => 'basic', 'cash' => '40.00', 'cents' => 4000, 'net' => '38.00', 'rewards' => 100],
            // The 80 EGP tier costs the 30 EGP difference, without a second wallet debit.
            ['mode' => 'upgrade', 'plan' => 'guided', 'cash' => '30.00', 'cents' => 3000, 'net' => '28.00', 'rewards' => 0],
        ];
        foreach ($stages as $index => $stage) {
            $quote = $this->postJson('/api/v1/course-checkouts', [
                'course_id' => $course->id,
                'access_plan_code' => $stage['plan'],
                'channel' => 'direct',
                'mode' => $stage['mode'],
            ])->assertOk()
                ->assertJsonPath('data.final_price', $stage['cents'])
                ->assertJsonPath('data.allocation.reward_coins', $stage['rewards']);
            $endpoint = '/api/v1/course-checkouts/'.$quote->json('data.id');
            $payment = $this->postJson($endpoint.'/authorize')->assertOk()
                ->assertJsonPath('data.status', 'pending_payment');
            $reference = $payment->json('data.payment.order_ref');
            $this->postJson($endpoint.'/authorize')->assertOk()
                ->assertJsonPath('data.payment.order_ref', $reference);
            $order = Order::byOrderRef($reference)->sole();
            self::assertSame($stage['cash'], $order->final_amount);

            $this->postJson($endpoint.'/resume')->assertOk()->assertJsonPath('data.status', 'pending_payment');
            self::assertSame($rewardBalance, (int) $user->fresh()->wallet_reward_coins);
            self::assertSame($index, CourseEnrollment::query()->where('user_id', $user->id)->count());
            self::assertSame(Order::FINANCIAL_PENDING, $order->fresh()->financial_status);

            $params = [
                'merchantOrderId' => $reference,
                'paymentStatus' => 'SUCCESS',
                'transactionId' => 'checkout-property-'.$stage['mode'],
                'currency' => 'EGP',
                'amount' => $stage['cash'],
            ];
            $params['signature'] = hash_hmac('sha256', http_build_query($params), 'checkout-sequence-test-key');
            $captures[$reference] = [
                'merchantOrderId' => $reference,
                'status' => 'CAPTURED',
                'transactionId' => $params['transactionId'],
                'currency' => 'EGP',
                'amount' => $stage['cash'],
                'netAmount' => $stage['net'],
            ];
            if ($stage['mode'] === 'purchase') {
                $purchaseOrderId = $order->id;
                $purchaseBrowserParams = $params;
            }
            $rewardBalance -= $stage['rewards'];

            foreach ([$first, $retry] as $source) {
                match ($source) {
                    'app return' => $this->postJson($endpoint.'/resume')->assertOk()
                        ->assertJsonPath('data.status', 'completed'),
                    'Kashier webhook' => $this->postJson('/payment/webhook', $params)->assertOk(),
                    'browser callback' => $this->get('/payment/callback?'.http_build_query($params))->assertOk(),
                };
                $settled = $order->fresh();
                self::assertSame(Order::STATUS_APPROVED, $settled->status);
                self::assertSame(Order::FINANCIAL_SETTLED, $settled->financial_status);
                self::assertSame($stage['cash'], $settled->final_amount);
                $enrollment = CourseEnrollment::query()->where('user_id', $user->id)->sole();
                self::assertTrue($enrollment->isActive());
                self::assertSame($purchaseOrderId, (int) $enrollment->order_id);
                self::assertSame($order->id, (int) $enrollment->access_plan_order_id);
                self::assertSame($stage['plan'], $enrollment->access_plan_snapshot['code']);
                self::assertSame(20, (int) $user->fresh()->wallet_purchased_coins);
                self::assertSame($rewardBalance, (int) $user->fresh()->wallet_reward_coins);
                self::assertSame(1, WalletTransaction::query()->where('user_id', $user->id)->where('direction', 'debit')->count());
                self::assertSame($index + 1, Order::query()->where('course_id', $course->id)->count());
                $capture = \Lunar\Models\Order::query()->findOrFail($order->id)->captures()->sole();
                self::assertSame($stage['cents'], $capture->amount->value);
            }
        }

        $this->get('/payment/callback?'.http_build_query($purchaseBrowserParams))->assertOk();
        $enrollment = CourseEnrollment::query()->where('user_id', $user->id)->sole();
        $upgradeOrder = Order::query()->where('parent_order_id', $purchaseOrderId)->sole();
        self::assertSame($upgradeOrder->id, (int) $enrollment->access_plan_order_id);
        self::assertSame('guided', $enrollment->access_plan_snapshot['code']);
        self::assertSame(100, (int) $user->fresh()->wallet_reward_coins);
        $stats = app(AdminCourseReportService::class)->accessPlanStats($course);
        self::assertSame([1, 40.0, 38.0, 100], [
            $stats['basic']['sales_count'], $stats['basic']['cash_gross_egp'], $stats['basic']['cash_net_known_egp'], $stats['basic']['reward_coins'],
        ]);
        self::assertSame([1, 30.0, 28.0, 0], [
            $stats['guided']['sales_count'], $stats['guided']['cash_gross_egp'], $stats['guided']['cash_net_known_egp'], $stats['guided']['reward_coins'],
        ]);
    }

    #[DataProvider('providerCaptureObservations')]
    public function test_checkout_and_reconciliation_use_the_payment_record_when_3ds_also_succeeds(?string $paymentStatus, bool $transactionFacts = false, bool $successEnvelope = false): void
    {
        [$user, $course] = $this->fixture(0, 200);
        $course->accessPlans()->where('code', 'basic')->update(['price_egp' => '50.00']);
        config([
            'kashier.mode' => 'test',
            'kashier.test.api_key' => 'course-capture-test-key',
            'kashier.test.secret_key' => 'course-capture-test-secret',
            'kashier.test.mid' => 'course-capture-test-merchant',
        ]);
        $this->actingAs($user, 'api');
        $quoteId = $this->postJson('/api/v1/course-checkouts', [
            'course_id' => $course->id, 'access_plan_code' => 'basic',
            'channel' => 'direct', 'mode' => 'purchase',
        ])->assertOk()->assertJsonPath('data.final_price', 4000)->json('data.id');
        $endpoint = '/api/v1/course-checkouts/'.$quoteId;
        $reference = $this->postJson($endpoint.'/authorize')->assertOk()
            ->assertJsonPath('data.status', 'pending_payment')->json('data.payment.order_ref');
        $order = Order::byOrderRef($reference)->sole();
        // The PAY and 3DS operation names are already covered by the
        // reconciliation transaction-ID fixture; this response omits order status.
        $transactions = [
            ['operation' => '3dsecure_verify', 'status' => 'SUCCESS', 'transactionId' => 'VERIFIED-CARD'],
        ];
        if ($paymentStatus !== null) {
            array_unshift($transactions, [
                'operation' => 'pay', 'status' => $paymentStatus, 'transactionId' => 'COURSE-CAPTURE',
            ]);
        }
        $orderFacts = ['merchantOrderId' => $reference, 'currency' => 'EGP', 'amount' => '40.00'];
        if ($transactionFacts) {
            $transactions[0] += $orderFacts;
            $transactions[1] += ['currency' => 'EGP', 'amount' => '20.00'];
            $transactions = array_reverse($transactions);
        }
        $provider = ['transactions' => $transactions] + ($transactionFacts ? [] : $orderFacts);
        if ($successEnvelope) {
            $provider['status'] = 'SUCCESS';
        }
        Http::preventStrayRequests();
        Http::fake([
            'https://test-api.kashier.io/payments/orders/'.$reference => Http::response(['response' => $provider]),
        ]);

        $captured = $paymentStatus === 'PAID';
        $expectedStatus = $captured ? 'completed' : 'pending_payment';
        $this->postJson($endpoint.'/resume')->assertOk()->assertJsonPath('data.status', $expectedStatus);
        $this->artisan('payments:reconcile-kashier', ['--restart' => true])->assertSuccessful();
        $this->postJson($endpoint.'/resume')->assertOk()->assertJsonPath('data.status', $expectedStatus);
        self::assertSame($captured ? 'COURSE-CAPTURE' : null, $order->fresh()->transaction_id);
        self::assertSame($captured ? Order::FINANCIAL_SETTLED : Order::FINANCIAL_PENDING, $order->fresh()->financial_status);
        self::assertSame($captured ? 1 : 0, CourseEnrollment::query()->where('course_id', $course->id)->count());
        self::assertSame($captured ? 100 : 200, $user->fresh()->wallet_reward_coins);
        $this->assertDatabaseCount('bills', $captured ? 1 : 0);
    }

    /** @return array<string, array{?string, bool?, bool?}> */
    public static function providerCaptureObservations(): array
    {
        return [
            '3DS only' => [null],
            'successful envelope with only 3DS' => [null, false, true],
            'payment pending before 3DS success' => ['PENDING'],
            'payment captured before 3DS success' => ['PAID'],
            'payment facts follow 3DS in the list' => ['PAID', true],
        ];
    }

    public function test_dashboard_shows_historical_plan_price_reward_debit_and_effective_cash_per_tier(): void
    {
        [$user, $course, $checkouts] = $this->fixture(0, 200);
        $course->accessPlans()->where('code', 'basic')->update(['price_egp' => '50.00']);
        $course->accessPlans()->where('code', 'guided')->update(['price_egp' => '80.00']);
        $staff = $this->user();
        $staff->forceFill(['role' => 'admin'])->save();
        $this->actingAs($staff, 'web');
        Filament::setCurrentPanel(Filament::getPanel('operations'));
        $view = fn (Order $order) => Livewire::test(ViewOrder::class, ['record' => $order->id]);
        $stats = fn () => app(AdminCourseReportService::class)->accessPlanStats($course->fresh());

        $quote = $checkouts->create($user, ['channel' => 'direct'] + $this->input($course));
        $payment = $checkouts->authorize($user, $quote['id']);
        $purchase = Order::byOrderRef($payment['payment']['order_ref'])->sole();
        $view($purchase)->assertSee('عملات المكافآت في عرض السعر')->assertSee('100 عملة رُكن')
            ->assertDontSee('المكافآت المخصومة فعليًا')->assertDontSee('400 عملة رُكن');
        self::assertSame(0, $stats()['basic']['sales_count']);
        app(KashierOrderSettlementService::class)->fulfillOrder($purchase, 'basic-payment', [
            'merchantOrderId' => $purchase->order_ref, 'currency' => 'EGP', 'amount' => '40.00', 'netAmount' => '38.00',
        ]);
        $course->accessPlans()->where('code', 'basic')->update(['price_egp' => '65.00']);
        $view($purchase)->assertSee('50.00 EGP')->assertSee('40.00 EGP')->assertSee('38.00 EGP')
            ->assertSee('قيمة خصم المكافآت')->assertSee('10.00 EGP')->assertSee('المكافآت المخصومة فعليًا')
            ->assertSee('100 عملة رُكن')->assertDontSee('400 عملة رُكن')->assertDontSee('65.00 EGP');

        $upgrade = $checkouts->create($user, ['course_id' => $course->id, 'access_plan_code' => 'guided', 'mode' => 'upgrade', 'channel' => 'direct']);
        $this->capture($user, $upgrade['id']);
        $upgraded = Order::query()->where('parent_order_id', $purchase->id)->sole();
        $view($upgraded)->assertSee('80.00 EGP')->assertSee('مبلغ الترقية قبل الخصم')->assertSee('30.00 EGP')
            ->assertDontSee('المكافآت المخصومة فعليًا');
        $grant = $this->basicGrantReceipt($this->user(), $course);
        $view($grant)->assertDontSee('سعر الباقة وقت الطلب');
        $tiers = $stats();
        self::assertSame(1, $tiers['basic']['sales_count']);
        self::assertSame(40.0, $tiers['basic']['cash_gross_egp']);
        self::assertSame(38.0, $tiers['basic']['cash_net_known_egp']);
        self::assertSame(100, $tiers['basic']['reward_coins']);
        self::assertSame(30.0, $tiers['guided']['cash_gross_egp']);
        self::assertFalse($tiers['guided']['cash_net_complete']);
        $studio = view('admin.courses.partials.edit.access-plans', [
            'course' => $course->fresh(), 'canViewCommercialReport' => true, 'planStats' => $tiers, 'enableEnglish' => false,
        ])->render();
        foreach (['40.00 جنيه', '38.00 جنيه', '30.00 جنيه', 'بانتظار التسوية'] as $figure) {
            self::assertStringContainsString($figure, $studio);
        }
        $upgraded->update(['financial_status' => Order::FINANCIAL_REFUNDED, 'reversed_at' => now()]);
        self::assertSame(0.0, $stats()['guided']['cash_gross_egp']);

        $legacy = Order::query()->create($purchase->only(['user_id', 'course_id', 'access_plan_id', 'access_plan_snapshot']) + [
            'payment_method' => Order::PAYMENT_METHOD_WALLET_COINS, 'order_ref' => (string) Str::uuid(),
            'amount' => 400, 'final_amount' => 400, 'status' => Order::STATUS_APPROVED, 'financial_status' => Order::FINANCIAL_SETTLED,
        ]);
        $view($legacy)->assertSee('400 عملة رُكن')->assertDontSee('50.00 EGP');
    }

    public function test_checkout_events_use_receipt_identity_and_original_times_without_device_sessions(): void
    {
        Queue::fake([DeliverOutboxEvent::class]);
        WebhookEndpoint::query()->create([
            'name' => 'Confirmed checkout', 'url' => 'https://webhook.test', 'secret' => str_repeat('s', 32),
            'events' => array_map(fn (string $event): string => 'product.'.$event, ProductEvent::CHECKOUT_TRANSITIONS),
            'is_active' => true,
        ]);
        [$user, $course, $service] = $this->fixture(500, 200);
        $quote = $service->create($user, $this->input($course));
        $this->capture($user, $quote['id']);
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
        $this->capture($user, $base['id']);
        $before = ProductEvent::query()->pluck('event_id')->all();
        $upgrade = $service->create($user, ['course_id' => $course->id,
            'access_plan_code' => 'guided', 'mode' => 'upgrade', 'channel' => 'direct']);
        self::assertSame('completed', $this->capture($user, $upgrade['id'])['status']);
        $service->resume($user, $upgrade['id']);
        self::assertSame($before, ProductEvent::query()->pluck('event_id')->all());
    }

    public function test_http_gets_are_read_only_and_another_account_cannot_resume(): void
    {
        [$user, $course] = $this->fixture(500, 200);
        $quote = app(CourseCheckoutService::class)->create($user, $this->input($course));
        $this->actingAs($user, 'api');
        $this->getJson('/api/v1/course-checkouts/'.$quote['id'])->assertOk()->assertJsonPath('data.status', 'quoted');
        self::assertSame(0, CourseEnrollment::query()->count());
        $other = $this->user();
        $this->actingAs($other, 'api')->postJson('/api/v1/course-checkouts/'.$quote['id'].'/resume')->assertNotFound();
        $this->actingAs($user, 'api')->postJson('/api/v1/course-checkouts/'.$quote['id'].'/authorize')->assertOk()->assertJsonPath('data.status', 'pending_payment');
        $this->postJson('/api/v1/course-checkouts/'.$quote['id'].'/authorize')->assertOk()->assertJsonPath('data.status', 'pending_payment');
        self::assertSame(0, CourseEnrollment::query()->count());
    }

    public function test_retired_wallet_purchase_cannot_grant_a_course(): void
    {
        [$user, $course] = $this->fixture(1000, 500);
        $this->actingAs($user, 'api')->postJson('/api/v1/courses/authorize', [
            'course_id' => $course->id, 'access_plan_code' => 'basic', 'expected_price' => 400,
            'idempotency_key' => 'legacy-new-policy-0001',
        ])->assertNotFound();
        self::assertSame(0, CourseEnrollment::query()->count());
        self::assertSame(500, (int) $user->fresh()->wallet_reward_coins);
    }

    public function test_verified_store_receipt_only_credits_the_wallet_and_cannot_buy_the_course(): void
    {
        [$user, $course, $service] = $this->fixture(0, 200);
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
        $first->assertJsonPath('data.credited', true)->assertJsonMissingPath('data.checkout.status')
            ->assertJsonPath('data.wallet.purchased_balance', 350)->assertJsonPath('data.wallet.reward_balance', 200);
        $this->postJson('/api/v1/store-purchases/verify', $body)->assertOk()->assertJsonMissingPath('data.checkout.status');
        self::assertSame(0, CourseEnrollment::query()->count());
        self::assertSame(200, (int) $user->fresh()->wallet_reward_coins);
    }

    public function test_direct_pending_funding_does_not_enroll_until_verified_approval(): void
    {
        [$user, $course, $service] = $this->fixture(0, 200);
        $quote = $service->create($user, $this->input($course));
        $service->authorize($user, $quote['id']);
        self::assertSame('pending_payment', $service->resume($user, $quote['id'])['status']);
        self::assertSame(0, CourseEnrollment::query()->count());
        self::assertSame(200, (int) $user->fresh()->wallet_reward_coins);
        $this->capture($user, $quote['id']);
        $service->resume($user, $quote['id']);
        self::assertSame(1, CourseEnrollment::query()->count());
        self::assertSame(120, (int) $user->fresh()->wallet_reward_coins);
    }

    public function test_a_store_profile_without_checkout_confirmation_only_recovers_wallet_credit(): void
    {
        [$user, $course, $service] = $this->fixture(0, 200);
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
        self::assertSame('pending_payment', $service->show($user, $quote['id'])['status']);
        $this->artisan('courses:resume-checkouts')->assertExitCode(0);
        self::assertSame(0, CourseEnrollment::query()->count());
    }

    public function test_returning_after_a_captured_kashier_payment_recovers_the_bound_course_once(): void
    {
        [$user, $course, $service] = $this->fixture(0, 200);
        $quote = $service->create($user, $this->input($course));
        $payment = $service->authorize($user, $quote['id'])['payment'];
        $order = Order::byOrderRef($payment['order_ref'])->sole();
        $interruptEnrollment = true;
        DB::connection()->beforeExecuting(static function (string $sql) use (&$interruptEnrollment): void {
            if ($interruptEnrollment && preg_match('/^insert into [`"]course_enrollments[`"] /i', $sql)) {
                $interruptEnrollment = false;
                throw new \RuntimeException('Enrollment write interrupted');
            }
        });
        try {
            $this->capture($user, $quote['id']);
            self::fail('The interrupted enrollment must roll the transaction back');
        } catch (\RuntimeException $exception) {
            self::assertSame('Enrollment write interrupted', $exception->getMessage());
        }
        self::assertFalse($interruptEnrollment);
        self::assertSame('pending_payment', $service->show($user, $quote['id'])['status']);
        self::assertSame(200, (int) $user->fresh()->wallet_reward_coins);
        self::assertSame(0, CourseEnrollment::query()->count());
        $this->capture($user, $quote['id']);
        $this->actingAs($user, 'api')->postJson('/api/v1/payment/reconcile/'.$order->order_ref)
            ->assertOk()->assertJsonPath('data.financial_status', Order::FINANCIAL_SETTLED);
        self::assertSame(1, CourseEnrollment::query()->count());
        self::assertSame(120, (int) $user->fresh()->wallet_reward_coins);
        self::assertSame(1, ProductEvent::where('event_name', 'purchase_completed')->count());
    }

    public function test_direct_http_binding_replays_completed_order_and_wrong_owner_rolls_back_new_order(): void
    {
        [$user, $course, $service] = $this->fixture(0, 200);
        $quote = $service->create($user, $this->input($course));
        $endpoint = '/api/v1/course-checkouts/'.$quote['id'].'/authorize';
        $this->actingAs($user, 'api')->postJson($endpoint)->assertOk()->assertJsonPath('data.status', 'pending_payment');
        $completed = $this->capture($user, $quote['id']);
        $this->postJson($endpoint)->assertOk()->assertJsonPath('data.purchase.order_id', $completed['purchase']['order_id']);
        $other = $this->user();
        $this->actingAs($other, 'api')->postJson($endpoint)->assertNotFound();
        self::assertSame(1, Order::where('course_id', $course->id)->count());
        self::assertSame(1, CourseEnrollment::query()->count());
    }

    public function test_browser_checkout_issues_a_scoped_domain_page_without_browser_login(): void
    {
        [$user, $course, $service] = $this->fixture(0, 200);
        $this->withoutMiddleware([AppFrontNameSpace::class]);
        Http::preventStrayRequests();
        $quote = $service->create($user, $this->input($course));
        $payment = $service->authorize($user, $quote['id'])['payment'];
        $url = $payment['checkout_url'];
        self::assertStringContainsString('/course-payment/'.$quote['id'].'?', $url);
        self::assertSame(parse_url(route('landing'), PHP_URL_HOST), parse_url($url, PHP_URL_HOST));
        self::assertStringNotContainsString('token=', $url);
        $order = Order::query()->where('order_ref', $payment['order_ref'])->firstOrFail();
        self::assertSame($order->id, CourseCheckout::query()->where('public_id', $quote['id'])->firstOrFail()->course_order_id);
        self::assertSame(0, CourseEnrollment::query()->count());
        $this->app['auth']->forgetGuards();
        $handoff = $this->get($url)->assertStatus(303)
            ->assertHeader('Referrer-Policy', 'no-referrer');
        $gatewayUrl = $handoff->headers->get('Location');
        self::assertSame('checkout.kashier.io', parse_url($gatewayUrl, PHP_URL_HOST));
        parse_str(parse_url($gatewayUrl, PHP_URL_QUERY), $gatewayQuery);
        self::assertSame($order->order_ref, $gatewayQuery['orderId']);
        self::assertSame('32.00', $gatewayQuery['amount']);
        self::assertSame(route('payment.callback'), $gatewayQuery['merchantRedirect']);
        self::assertSame(0, CourseEnrollment::query()->count());
        $this->get(str_replace('order='.$order->id, 'order=999999', $url))->assertForbidden();
        $this->get(route('course-payment.show', ['checkoutId' => $quote['id'], 'order' => $order->id]))->assertForbidden();
        self::assertSame($order->order_ref, $service->authorize($user, $quote['id'])['payment']['order_ref']);
        self::assertSame(1, Order::where('course_id', $course->id)->count());
        app(KashierOrderSettlementService::class)->fulfillOrder($order, 'browser-payment-test', [
            'merchantOrderId' => $order->order_ref, 'currency' => 'EGP', 'amount' => '32.00',
        ]);
        $this->get($url)->assertStatus(410);
        self::assertSame('completed', $service->show($user, $quote['id'])['status']);
        $settled = $order->fresh();
        self::assertTrue($settled->isDirectCoursePayment());
        self::assertNull(\App\Services\AdminOrderSettlementService::refusalFor($settled));
        self::assertSame(1, CourseEnrollment::query()->count());
        self::assertSame('completed', $service->authorize($user, $quote['id'])['status']);
        self::assertSame(1, CourseEnrollment::query()->count());
    }

    public function test_checkout_read_does_not_offer_a_link_if_payment_settles_during_its_fresh_link_check(): void
    {
        [$user, $course, $service] = $this->fixture(0, 200);
        Http::preventStrayRequests();
        $quote = $service->create($user, $this->input($course));
        $payment = $service->authorize($user, $quote['id'])['payment'];
        $order = Order::query()->where('order_ref', $payment['order_ref'])->sole();
        $settledDuringRead = false;
        DB::connection()->beforeExecuting(static function (string $sql) use ($order, &$settledDuringRead): void {
            $isLinkLookup = str_starts_with($sql, 'select') && str_contains($sql, '"course_checkouts"')
                && str_contains($sql, '"course_order_id" = ?');
            if ($settledDuringRead || $isLinkLookup === false) {
                return;
            }

            $settledDuringRead = true;
            app(KashierOrderSettlementService::class)->fulfillOrder($order, 'settlement-during-link-read', [
                'merchantOrderId' => $order->order_ref, 'currency' => 'EGP', 'amount' => '32.00',
            ]);
        });

        $url = '/api/v1/course-checkouts/'.$quote['id'];
        $this->actingAs($user, 'api')->getJson($url)->assertOk()
            ->assertJsonPath('data.payment.can_resume', false)
            ->assertJsonMissingPath('data.payment.checkout_url');
        self::assertTrue($settledDuringRead);
        $this->getJson($url)->assertOk()->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.purchase.order_id', $order->id);
        self::assertSame(1, CourseEnrollment::query()->count());
        self::assertSame(1, Order::query()->count());
    }

    public function test_browser_checkout_requires_the_deadline_stored_on_the_issued_order(): void
    {
        [$user, $course, $service] = $this->fixture(0, 200);
        $this->withoutMiddleware([AppFrontNameSpace::class]);
        Http::preventStrayRequests();
        $quote = $service->create($user, $this->input($course));
        $payment = $service->authorize($user, $quote['id'])['payment'];
        $order = Order::query()->where('order_ref', $payment['order_ref'])->sole();
        self::assertNotNull($order->checkout_expires_at);
        // A restored row without its recorded deadline cannot open a payment page.
        DB::table('orders')->where('id', $order->id)->update(['checkout_expires_at' => null]);

        $this->actingAs($user, 'api')->getJson('/api/v1/course-checkouts/'.$quote['id'])->assertOk()
            ->assertJsonPath('data.status', 'pending_payment')
            ->assertJsonPath('data.payment.order_ref', $order->order_ref)
            ->assertJsonPath('data.payment.can_resume', false)
            ->assertJsonMissingPath('data.payment.checkout_url');
        $this->get($payment['checkout_url'])->assertGone();
        self::assertSame(Order::STATUS_PENDING, $order->fresh()->status);
        self::assertSame(0, CourseEnrollment::query()->count());
    }

    public function test_browser_checkout_requires_a_course_and_rejects_wrong_owner(): void
    {
        [$user, $course, $service] = $this->fixture(0, 200);
        $this->withoutMiddleware([AppFrontNameSpace::class]);
        $this->actingAs($user, 'api')->postJson('/api/v1/course-checkouts', ['channel' => 'direct'])
            ->assertUnprocessable()->assertJsonValidationErrors('course_id');
        foreach (['/recharge', '/recharge/auth/google', '/recharge/orders/old', '/recharge/callback'] as $path) {
            $this->get($path)->assertNotFound();
        }
        $this->post('/recharge/checkout')->assertNotFound();
        self::assertSame(0, Order::count());
        $quote = $service->create($user, $this->input($course));
        $other = $this->user();
        $this->actingAs($other, 'api')->postJson('/api/v1/course-checkouts/'.$quote['id'].'/authorize')->assertNotFound();
        self::assertSame(0, Order::count());
    }

    public function test_unknown_provider_state_cannot_offer_to_reopen_payment_after_resume_or_cancel(): void
    {
        [$user, $course, $service] = $this->fixture(0, 200);
        Http::fake(['*' => Http::response([], 503)]);
        $quote = $service->create($user, $this->input($course));
        $order = $service->authorize($user, $quote['id'])['payment'];
        $this->actingAs($user, 'api');
        foreach (['resume', 'cancel'] as $action) {
            $this->postJson('/api/v1/course-checkouts/'.$quote['id'].'/'.$action)->assertOk()
                ->assertJsonPath('data.status', 'pending_payment')
                ->assertJsonPath('data.payment.order_ref', $order['order_ref'])
                ->assertJsonPath('data.payment.can_resume', false)
                ->assertJsonMissingPath('data.payment.checkout_url');
        }
    }

    public function test_issued_direct_payment_outlives_the_quote_and_late_settlement_fulfills_once(): void
    {
        [$user, $course, $service] = $this->fixture(0, 200);
        $this->withoutMiddleware([AppFrontNameSpace::class]);
        Http::preventStrayRequests();
        $input = $this->input($course);
        $quote = $service->create($user, $input);
        $checkout = CourseCheckout::query()->where('public_id', $quote['id'])->sole();
        $terms = array_replace($checkout->terms, ['selected_package' => null, 'recommended_packages' => []]);
        // A quote persisted by a previous release keeps its original commercial hash.
        DB::table('course_checkouts')->where('id', $checkout->id)->update([
            'terms' => json_encode($terms, JSON_THROW_ON_ERROR),
        ]);

        $authorization = $service->authorize($user, $quote['id']);
        self::assertSame('pending_payment', $authorization['status']);
        self::assertSame($quote['final_price'], $authorization['final_price']);
        self::assertArrayNotHasKey('selected_package', $authorization);
        self::assertArrayNotHasKey('recommended_packages', $authorization);
        $url = $authorization['payment']['checkout_url'];
        $this->travel(16)->minutes();
        self::assertSame('pending_payment', $service->resume($user, $quote['id'])['status']);
        self::assertTrue($service->show($user, $quote['id'])['payment']['can_resume']);
        self::assertSame($quote['id'], $service->latest($user, $course->id)['id']);
        $this->get($url)->assertStatus(303);
        self::assertSame(1, Order::where('course_id', $course->id)->count());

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
        $completed = $this->capture($user, $quote['id']);
        self::assertSame('completed', $completed['status']);
        self::assertSame($completed['purchase'], $service->resume($user, $quote['id'])['purchase']);
        self::assertSame(1, CourseEnrollment::query()->where('user_id', $user->id)->count());
        self::assertSame(0, (int) $user->fresh()->wallet_purchased_coins);
        self::assertSame(120, (int) $user->fresh()->wallet_reward_coins);
        self::assertSame($terms, $checkout->refresh()->terms);
        $this->travelBack();
    }

    public function test_cash_payment_grants_the_tier_even_if_its_old_coin_floor_exceeds_the_old_coin_price(): void
    {
        [$user, $course, $service] = $this->fixture(0, 200);
        $course->accessPlans()->where('code', 'guided')->update(['price_coins' => 0, 'minimum_paid_coins' => 600]);
        $quote = $service->create($user, array_replace($this->input($course), ['access_plan_code' => 'guided']));
        self::assertSame('completed', $this->capture($user, $quote['id'])['status']);
        $terms = app(\App\Services\CourseAccessPlanService::class)->termsForEnrollment(CourseEnrollment::query()->sole());
        self::assertSame('guided', $terms['code']);
        self::assertTrue($terms['chat_enabled']);
    }

    public function test_a_cancelled_payment_grants_only_on_later_verified_capture(): void
    {
        [$user, $course, $service] = $this->fixture(0, 200);
        $quote = $service->create($user, $this->input($course));
        $order = Order::byOrderRef($service->authorize($user, $quote['id'])['payment']['order_ref'])->sole();
        $settlements = app(KashierOrderSettlementService::class);
        $settlements->cancelPendingOrder($order, ['provider_status' => 'FAILED']);
        self::assertFalse(\App\Models\CourseCheckout::query()->awaitingSettlement()->where('user_id', $user->id)->exists());
        self::assertSame('cancelled', $service->resume($user, $quote['id'])['status']);
        self::assertSame(0, CourseEnrollment::query()->count());
        self::assertSame(200, (int) $user->fresh()->wallet_reward_coins);
        $evidence = ['merchantOrderId' => $order->order_ref, 'currency' => 'EGP', 'amount' => $order->final_amount];
        $settlements->fulfillOrder($order, 'bank-late-capture', $evidence);
        $settlements->fulfillOrder($order, 'bank-late-capture', $evidence);
        self::assertSame(1, CourseEnrollment::query()->count());
        self::assertSame(120, (int) $user->fresh()->wallet_reward_coins);
    }

    public function test_a_reversal_before_capture_closes_the_pending_checkout_in_the_order_transaction(): void
    {
        [$user, $course, $service] = $this->fixture(0, 200);
        $quote = $service->create($user, $this->input($course));
        $order = Order::byOrderRef($service->authorize($user, $quote['id'])['payment']['order_ref'])->sole();
        $checkout = CourseCheckout::where('public_id', $quote['id'])->sole();
        $reverse = fn () => app(OrderLifecycleService::class)->registerReversal(
            $order, Order::FINANCIAL_REFUNDED, 'Provider refund', 'refund-before-capture'
        );

        DB::beginTransaction();
        try {
            $reverse();
            self::assertSame('cancelled', $checkout->fresh()->status);
        } finally {
            DB::rollBack();
        }
        self::assertSame('pending_payment', $checkout->fresh()->status);
        self::assertSame(Order::STATUS_PENDING, $order->fresh()->status);
        $reverse();
        $reverse();
        self::assertSame('cancelled', $checkout->fresh()->status);
        self::assertSame(Order::FINANCIAL_REFUNDED, $order->fresh()->financial_status);
        self::assertSame(0, CourseEnrollment::query()->count());
        self::assertSame(200, (int) $user->fresh()->wallet_reward_coins);

        $another = $service->create($user, $this->input($course));
        $service->authorize($user, $another['id']);
        // Older workers could leave precisely this pair of committed states.
        $checkout->fresh()->update(['status' => 'pending_payment', 'error_code' => null]);
        $lock = \Illuminate\Support\Facades\Cache::lock('release:finalize-backfills:v1', 900);
        self::assertTrue($lock->get());
        try {
            $this->artisan('rokn:release-finalize', ['--old-workers-drained' => true])->assertFailed();
            self::assertSame('pending_payment', $checkout->fresh()->status);
        } finally {
            $lock->release();
        }
        $this->artisan('rokn:release-finalize', ['--old-workers-drained' => true])->assertSuccessful();
        self::assertSame('cancelled', $checkout->fresh()->status);
        self::assertSame('pending_payment', CourseCheckout::where('public_id', $another['id'])->value('status'));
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

    public function test_projects_only_higher_plan_is_upgradeable_but_basic_is_never_an_upgrade(): void
    {
        [$user, $course, $service] = $this->fixture(2000, 500);
        $course->accessPlans()->where('code', 'basic')->update(['projects_enabled' => false, 'certificate_enabled' => false]);
        $course->accessPlans()->where('code', 'guided')->update(['chat_enabled' => false, 'chat_message_limit' => 0,
            'chat_token_budget' => 0, 'ai_budget_usd' => 0, 'request_reserve_usd' => 0,
            'projects_enabled' => true, 'certificate_enabled' => true]);
        $base = $service->create($user, $this->input($course));
        self::assertSame('completed', $this->capture($user, $base['id'])['status']);
        $this->actingAs($user, 'api')->getJson('/api/v1/courses/'.$course->id.'/full-track-upgrade?target_plan_code=guided&required_feature=project_submission')
            ->assertOk()->assertJsonPath('data.target_plan_code', 'guided');
        $upgrade = $service->create($user, ['course_id' => $course->id, 'access_plan_code' => 'guided', 'mode' => 'upgrade', 'channel' => 'direct', 'required_feature' => 'project_submission']);
        self::assertSame('completed', $this->capture($user, $upgrade['id'])['status']);
        $this->postJson('/api/v1/course-checkouts', ['course_id' => $course->id, 'access_plan_code' => 'basic', 'mode' => 'upgrade', 'channel' => 'direct', 'required_feature' => 'project_submission'])
            ->assertStatus(409)->assertJsonPath('code', 'full_track_upgrade_not_available');
        self::assertSame('guided', CourseEnrollment::query()->where('user_id', $user->id)->firstOrFail()->access_plan_snapshot['code']);
    }

    public function test_http_refusal_of_a_second_payment_names_the_pending_checkout(): void
    {
        [$user, $course, $service] = $this->fixture(0, 200);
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
        $this->actingAs($user, 'api')->getJson('/api/v1/courses/'.$course->id.'/full-track-upgrade')
            ->assertForbidden()
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', CourseCheckoutRejected::COURSE_ACCESS_REQUIRED);

        $course->accessPlans()->where('code', 'mentor')->update(['certificate_enabled' => false]);
        $mentor = $service->create($user, array_replace($this->input($course), ['access_plan_code' => 'mentor']));
        self::assertSame('completed', $this->capture($user, $mentor['id'])['status']);
        $before = [(int) $user->fresh()->wallet_coins, WalletTransaction::query()->count(), Order::query()->count()];

        $this->getJson('/api/v1/courses/'.$course->id.'/full-track-upgrade')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('code', 'full_track_already_available')
            ->assertJsonPath('data.already_upgraded', true)
            ->assertJsonPath('data.upgrade_available', false)
            ->assertJsonPath('data.available_plan_codes', [])
            ->assertJsonPath('data.chat_available', true)
            ->assertJsonPath('data.certificate_available', false)
            ->assertJsonPath('data.course_revision', 1);
        $this->getJson('/api/v1/courses/'.$course->id.'/details')
            ->assertOk()
            ->assertJsonPath('data.certificate_included', false);
        $this->getJson('/api/v1/courses/'.$course->id.'/full-track-upgrade?target_plan_code=mentor')
            ->assertStatus(409)
            ->assertJsonPath('code', CourseCheckoutRejected::FULL_TRACK_UPGRADE_NOT_AVAILABLE);

        self::assertSame($before, [(int) $user->fresh()->wallet_coins, WalletTransaction::query()->count(), Order::query()->count()]);
    }

    public function test_upgrade_quote_checks_expiry_after_acquiring_the_course_lock(): void
    {
        [$user, $course, $service] = $this->fixture(2000, 0);
        $quote = $service->create($user, $this->input($course));
        self::assertSame('completed', $this->capture($user, $quote['id'])['status']);
        $expiry = CarbonImmutable::now()->addSecond();
        CourseEnrollment::query()->sole()->forceFill(['expires_at' => $expiry])->save();
        $endpoint = '/api/v1/courses/'.$course->id.'/full-track-upgrade?target_plan_code=guided';
        $this->actingAs($user, 'api')->getJson($endpoint)->assertOk()
            ->assertJsonPath('data.target_plan_code', 'guided');
        $orderCount = Order::query()->where('user_id', $user->id)->count();

        $advanced = false;
        DB::connection()->beforeExecuting(static function (string $sql) use ($expiry, &$advanced): void {
            if ($advanced === false && str_contains($sql, 'from "courses"') && str_contains($sql, '/* lock:shared */')) {
                $advanced = true;
                CarbonImmutable::setTestNow($expiry->addSecond());
            }
        });
        $response = null;
        $locks = $this->recordLocks(function () use ($endpoint, &$response): void {
            $response = $this->getJson($endpoint);
        });

        self::assertTrue($advanced);
        self::assertSame(['users:shared', 'courses:shared'], array_slice($locks, 0, 2));
        $response->assertForbidden()->assertJsonPath('code', CourseCheckoutRejected::COURSE_ACCESS_REQUIRED);
        self::assertSame($orderCount, Order::query()->where('user_id', $user->id)->count());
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
        self::assertSame($first['id'], $service->latest($user, $course->id)['id']);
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
        $this->artisan('courses:resume-checkouts')->assertExitCode(0);
        self::assertSame('pending_payment', $service->show($user, $quote['id'])['status']);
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
            self::assertSame('completed', $this->capture($user, $quote['id'])['status']);
            app(AwardLevelBadge::class)->handle(new CourseCompleted($user, $badgeCourse));
        }

        $profileUrl = '/api/v1/user/profile?include_badges=1';
        $this->actingAs($user->fresh(), 'api')->getJson($profileUrl)->assertOk()->assertJsonCount(2, 'data.earned_badges');

        $orders = app(OrderLifecycleService::class);
        $purchase = Order::where('user_id', $user->id)->where('course_id', $course->id)->sole();
        $refund = $orders->registerReversal($purchase, Order::FINANCIAL_REFUNDED, 'Verified refund', 'badge:refund');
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

    public function test_coupon_codes_are_indexed_and_unique_after_normalization(): void
    {
        [$user, $course, $service] = $this->fixture(1000, 0);
        $coupon = Coupon::query()->forceCreate(['name_ar' => 'Discount', 'name_en' => 'Discount',
            'code' => " half\u{200F}price\u{0665} ", 'balance' => 50, 'active' => true]);
        self::assertSame('HALFPRICE5', $coupon->fresh()->code);

        self::assertTrue(Schema::hasIndex('coupons', 'coupons_code_unique'));

        $this->expectException(UniqueConstraintViolationException::class);
        Coupon::query()->forceCreate(['name_ar' => 'Copy', 'name_en' => 'Copy',
            'code' => 'HalfPrice5', 'balance' => 10, 'active' => true]);
    }

    public function test_upgrade_order_is_identified_by_its_purpose_not_its_note(): void
    {
        [$user, $course, $service] = $this->fixture(2000, 0);
        $base = $service->create($user, $this->input($course));
        $paid = $this->capture($user, $base['id']);
        $original = Order::findOrFail($paid['purchase']['order_id']);
        self::assertFalse($original->isCoursePlanUpgrade());
        $upgrade = $service->create($user, ['mode' => 'upgrade', 'access_plan_code' => 'guided'] + $this->input($course));
        $settled = $this->capture($user, $upgrade['id']);
        $order = Order::findOrFail($settled['purchase']['order_id']);
        $order->update(['notes' => 'Edited by support']);
        self::assertTrue($order->fresh()->isCoursePlanUpgrade());
        self::assertEquals($original->id, $order->parent_order_id);
        self::assertSame($settled['purchase'], $service->resume($user, $upgrade['id'])['purchase']);
        $this->expectException(\LogicException::class);
        $order->forceFill(['purpose' => 'something_else'])->save();
    }

    #[DataProvider('unsupportedCourseApprovals')]
    public function test_course_access_cannot_be_granted_through_a_retired_order_approval(string $method, string $status): void
    {
        [$user, $course] = $this->fixture(0, 0);
        $order = Order::query()->create(['user_id' => $user->id, 'course_id' => $course->id,
            'payment_method' => $method, 'amount' => 65, 'discount_amount' => 0, 'final_amount' => 65,
            'status' => $status, 'financial_status' => Order::FINANCIAL_PENDING]);
        $before = $order->fresh()->getAttributes();

        try {
            app(OrderLifecycleService::class)->approve($order, null, null, true);
            self::fail('A retired course approval granted access.');
        } catch (\DomainException $exception) {
            self::assertSame('Course purchases require their verified Kashier checkout.', $exception->getMessage());
        }
        self::assertSame($before, $order->fresh()->getAttributes());
        self::assertSame(0, CourseEnrollment::query()->where('user_id', $user->id)->count());
        self::assertSame(0, WalletTransaction::query()->where('user_id', $user->id)->count());
        self::assertSame(0, Bill::query()->where('order_id', $order->id)->count());
    }

    public static function unsupportedCourseApprovals(): iterable
    {
        foreach ([Order::PAYMENT_METHOD_ONLINE, Order::PAYMENT_METHOD_WALLET,
            Order::PAYMENT_METHOD_WALLET_COINS, Order::PAYMENT_METHOD_COURSE_CODE] as $method) {
            foreach ([Order::STATUS_PENDING, Order::STATUS_APPROVED] as $status) {
                yield "$method $status" => [$method, $status];
            }
        }
    }

    public function test_enrollment_writer_preserves_each_access_source_rule(): void
    {
        [$user, $course, $service] = $this->fixture(3000, 0);
        $writer = app(CourseEnrollmentWriter::class);

        // Course payment: the paid plan and both order lineages.
        $base = $service->create($user, $this->input($course));
        $this->capture($user, $base['id']);
        $enrollment = CourseEnrollment::query()->where('user_id', $user->id)->firstOrFail();
        $baseOrderId = (int) $enrollment->order_id;
        self::assertSame($baseOrderId, (int) $enrollment->access_plan_order_id);
        self::assertSame('basic', $enrollment->access_plan_snapshot['code']);

        // Upgrade: plan lineage only; AI usage is not reset.
        $usage = AiEntitlementUsage::query()->create(['enrollment_id' => $enrollment->id,
            'feature' => 'course_chat', 'used_requests' => 3, 'reserved_requests' => 0, 'used_tokens' => 0,
            'reserved_tokens' => 0, 'used_cost_usd' => 0, 'reserved_cost_usd' => 0]);
        $upgrade = $service->create($user, ['course_id' => $course->id, 'access_plan_code' => 'guided', 'mode' => 'upgrade', 'channel' => 'direct']);
        $this->capture($user, $upgrade['id']);
        $enrollment->refresh();
        self::assertSame($baseOrderId, (int) $enrollment->order_id);
        self::assertNotSame($baseOrderId, (int) $enrollment->access_plan_order_id);
        self::assertSame('guided', $enrollment->access_plan_snapshot['code']);
        self::assertTrue($usage->exists && AiEntitlementUsage::query()->whereKey($usage->id)->exists());

        // Course code: free access on the lowest (basic) plan, paid plan never carried over, AI rows kept.
        $codeOrder = $this->basicGrantReceipt($user, $course);
        $grant = DB::transaction(fn (): array => $writer->grantCourseCode((int) $user->id, (int) $course->id, $codeOrder));
        self::assertFalse($grant['created']);
        $enrollment->refresh();
        self::assertSame((int) $codeOrder->id, (int) $enrollment->order_id);
        self::assertSame((int) $codeOrder->id, (int) $enrollment->access_plan_order_id);
        self::assertSame('basic', $enrollment->access_plan_snapshot['code']);
        self::assertNotNull($enrollment->access_plan_id);
        self::assertTrue(AiEntitlementUsage::query()->whereKey($usage->id)->exists());

        // Repurchase over an inactive row starts a fresh AI cycle.
        $enrollment->forceFill(['is_active' => false])->save();
        $quote = $service->create($user->fresh(), $this->input($course));
        $repurchase = $this->capture($user, $quote['id']);
        $enrollment->refresh();
        self::assertTrue($enrollment->is_active);
        self::assertSame((int) $repurchase['purchase']['order_id'], (int) $enrollment->order_id);
        self::assertSame((int) $repurchase['purchase']['order_id'], (int) $enrollment->access_plan_order_id);
        self::assertSame('basic', $enrollment->access_plan_snapshot['code']);
        self::assertFalse(AiEntitlementUsage::query()->where('enrollment_id', $enrollment->id)->exists());
        self::assertSame(1, CourseEnrollment::query()->where('user_id', $user->id)->count());

        // A first course-code grant creates the row on the basic plan.
        $other = $this->user();
        $otherOrder = $this->basicGrantReceipt($other, $course);
        $created = DB::transaction(fn (): array => $writer->grantCourseCode((int) $other->id, (int) $course->id, $otherOrder));
        self::assertTrue($created['created']);
        self::assertSame('basic', $created['enrollment']->access_plan_snapshot['code']);
        self::assertTrue((bool) $created['enrollment']->is_active);
    }

    public function test_retired_quote_and_native_funding_cannot_start_a_new_purchase(): void
    {
        [$user, $course] = $this->fixture(1000, 0);
        $this->actingAs($user, 'api')->postJson('/api/v1/courses/purchase-quote', [
            'course_id' => $course->id, 'access_plan_code' => 'basic',
        ])->assertNotFound();
        $this->postJson('/api/v1/payment/initiate', ['package_id' => 1])->assertNotFound();
        $this->postJson('/api/v1/course-checkouts', ['channel' => 'google'] + $this->input($course))
            ->assertUnprocessable()->assertJsonValidationErrors('channel');
        self::assertSame(0, Order::query()->where('course_id', $course->id)->count());
    }

    private function input(Course $course): array
    {
        return ['course_id' => $course->id, 'access_plan_code' => 'basic', 'mode' => 'purchase', 'channel' => 'direct'];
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
            $course->accessPlans()->create($definition + ['price_egp' => $definition['price_coins'] / 10]);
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
