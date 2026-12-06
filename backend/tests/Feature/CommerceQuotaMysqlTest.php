<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\CoinTaskRejected;
use App\Exceptions\CourseCheckoutRejected;
use App\Models\CoinEarningMethod;
use App\Models\Coupon;
use App\Models\CouponRedemption;
use App\Models\Course;
use App\Models\CourseModule;
use App\Models\CourseSection;
use App\Models\Lesson;
use App\Models\Order;
use App\Models\Package;
use App\Models\User;
use App\Models\UserCoinTaskAttempt;
use App\Models\WalletTransaction;
use App\Services\CoinTaskService;
use App\Services\CourseCouponService;
use App\Services\CoursePurchaseAction;
use App\Services\FinancialProvenanceService;
use App\Services\WalletService;
use App\Services\WhatsAppLinkService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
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
        Queue::fake();
        $writer = DB::connection();
        self::assertTrue(app()->environment('testing'));
        self::assertSame('mysql', $writer->getDriverName());
        self::assertMatchesRegularExpression('/(?:^|_)test(?:_|$)/i', $writer->getDatabaseName());
        config(['database.connections.quota_reader' => [
            ...$writer->getConfig(), 'name' => 'quota_reader', 'isolation_level' => 'REPEATABLE READ',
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
            $this->afterConsistentRead('user_coin_earnings',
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
            $this->deleteLearners($winner, $learner);
            $method->forceDelete();
        }
    }

    public function test_two_verified_whatsapp_links_only_credit_the_last_reward_once(): void
    {
        config(['whatsapp.enabled' => true, 'whatsapp.linking.bot_phone' => '201001234567']);
        $winner = $this->learner();
        $learner = $this->learner();
        $method = CoinEarningMethod::query()->create([
            'title_ar' => 'واتساب', 'title_en' => 'Link WhatsApp', 'coins_amount' => 1,
            'action_key' => 'link_whatsapp', 'campaign_key' => (string) Str::uuid(),
            'is_active' => true, 'total_claim_limit' => 1, 'requires_external_visit' => true,
        ]);
        $links = app(WhatsAppLinkService::class);
        try {
            $messages = [];
            foreach ([$winner, $learner] as $student) {
                $link = $links->createLink($student, $method);
                parse_str((string) parse_url($link['action_url'], PHP_URL_QUERY), $query);
                $messages[] = $query['text'];
            }
            $this->afterConsistentRead('coin_earning_methods',
                function () use ($links, $messages): void {
                    self::assertSame(1, $links->linkInbound('201012345671', $messages[0])['earned_coins']);
                },
                function () use ($links, $messages): void {
                    $result = $links->linkInbound('201012345672', $messages[1]);
                    self::assertTrue($result['matched']);
                    self::assertTrue($result['reward_unavailable']);
                    self::assertSame(0, $result['earned_coins']);
                }
            );
            self::assertTrue($learner->whatsappConnection()->exists());
            self::assertSame(1, $method->userEarnings()->count());
        } finally {
            $this->deleteLearners($winner, $learner);
            $method->forceDelete();
        }
    }

    public function test_locked_purchase_quote_reads_the_last_committed_redemption(): void
    {
        $winner = $this->learner();
        $learner = $this->learner();
        $course = Course::forceCreate(['is_catalog_visible' => true, 'is_coming_soon' => false, 'name_ar' => 'كورس', 'name_en' => 'Quota course',
            'description_ar' => 'كورس', 'description_en' => 'Course', 'price' => 100, 'course_type' => 'online']);
        $lesson = Lesson::forceCreate(['list_id' => $course->id, 'title_ar' => 'ريل', 'duration_minutes' => 1]);
        $module = CourseModule::create(['course_id' => $course->id, 'title_ar' => 'وحدة', 'order' => 1]);
        CourseSection::create(['course_id' => $course->id, 'module_id' => $module->id, 'title_ar' => 'ريل', 'section_type' => 'lesson',
            'sectionable_type' => Lesson::class, 'sectionable_id' => $lesson->id, 'order' => 1]);
        $course->accessPlans()->create(['code' => 'basic', 'name_ar' => 'مشاهدة', 'price_coins' => 100,
            'is_active' => true, 'sort_order' => 1]);
        $coupon = Coupon::forceCreate(['name_ar' => 'خصم', 'name_en' => 'Discount', 'balance' => 10,
            'code' => strtoupper(Str::random(12)), 'active' => true, 'max_redemptions' => 1]);
        $order = Order::create(['user_id' => $winner->id, 'course_id' => $course->id,
            'amount' => 100, 'discount_amount' => 10, 'final_amount' => 90,
            'payment_method' => Order::PAYMENT_METHOD_WALLET_COINS, 'status' => Order::STATUS_APPROVED]);
        $package = Package::create(['name_ar' => 'رصيد', 'name_en' => 'Credit', 'price' => 100, 'coins' => 100]);
        $funding = Order::create(['user_id' => $learner->id, 'package_id' => $package->id, 'package_coins' => 100,
            'payment_method' => Order::PAYMENT_METHOD_KASHIER, 'amount' => 100, 'discount_amount' => 0,
            'final_amount' => 100, 'status' => Order::STATUS_APPROVED, 'financial_status' => Order::FINANCIAL_SETTLED,
            'approved_at' => now()]);
        $credit = app(WalletService::class)->credit($learner->id, 100, 'package_purchase', (string) Str::uuid(),
            $funding, ['package_id' => $package->id], WalletTransaction::BUCKET_PAID);
        app(FinancialProvenanceService::class)->recordPaidPackageCredit($funding, $credit);
        $coupons = app(CourseCouponService::class);
        try {
            $this->afterConsistentRead('course_access_plans',
                fn () => DB::transaction(function () use ($coupons, $winner, $course, $coupon, $order): void {
                    $quote = $coupons->quote($winner->id, $course->id, 100, 0, $coupon->code, true);
                    CouponRedemption::create(['coupon_id' => $coupon->id, 'user_id' => $winner->id,
                        'course_id' => $course->id, 'order_id' => $order->id, 'coupon_code' => $coupon->code,
                        'discount_percentage' => $quote['percentage'], 'discount_coins' => $quote['discount'],
                        'redeemed_at' => now()]);
                }),
                function () use ($learner, $course, $coupon): void {
                    try {
                        $purchase = app(CoursePurchaseAction::class)->execute($learner, $course, 'basic', null, 90, null, $coupon->code);
                        self::fail(sprintf('The second order %d was charged %d coins with %d coupon redemptions.',
                            $purchase['order']->id, $purchase['order']->final_amount,
                            CouponRedemption::where('coupon_id', $coupon->id)->count()));
                    } catch (CourseCheckoutRejected $exception) {
                        self::assertSame(CourseCheckoutRejected::COUPON_QUOTA_REACHED, $exception->getMessage());
                    }
                }
            );
            self::assertSame(1, $coupon->redemptions()->count());
            self::assertSame(100, (int) $learner->fresh()->wallet_purchased_coins);
        } finally {
            $transactions = DB::table('wallet_transactions')->where('user_id', $learner->id)->pluck('id');
            DB::table('wallet_debit_allocations')->whereIn('wallet_transaction_id', $transactions)->delete();
            DB::table('wallet_credit_lots')->where('user_id', $learner->id)->delete();
            $coupon->redemptions()->delete();
            DB::table('course_enrollments')->where('user_id', $learner->id)->where('course_id', $course->id)->delete();
            DB::table('orders')->whereIn('user_id', [$winner->id, $learner->id])->delete();
            $package->delete();
            $coupon->forceDelete();
            $lesson->delete();
            $course->forceDelete();
            $this->deleteLearners($winner, $learner);
        }
    }

    private function learner(): User
    {
        return User::query()->forceCreate(['name' => 'Quota fixture', 'email' => Str::uuid().'@example.test',
            'role' => 'client', 'active' => true]);
    }

    private function deleteLearners(User ...$learners): void
    {
        $ids = array_map(static fn (User $learner) => $learner->id, $learners);
        DB::table('wallet_transactions')->whereIn('user_id', $ids)->delete();
        DB::table('users')->whereIn('id', $ids)->delete();
    }

    private function afterConsistentRead(string $snapshotTable, callable $winner, callable $loser): void
    {
        $original = DB::getDefaultConnection();
        $reader = DB::connection('quota_reader');
        $observed = false;
        DB::listen(static function (QueryExecuted $query) use (&$observed, $reader, $original, $snapshotTable, $winner): void {
            if ($observed || $query->connection !== $reader || ! $reader->transactionLevel()
                || ! str_contains($query->sql, 'from `'.$snapshotTable.'`')
                || str_contains($query->sql, 'for update') || str_contains($query->sql, 'lock in share mode')) {
                return;
            }
            // The loser has just taken its real checkout/claim snapshot, before it locks the shared quota.
            $observed = true;
            DB::setDefaultConnection($original);
            try {
                $winner();
            } finally {
                DB::setDefaultConnection('quota_reader');
            }
        });
        try {
            DB::setDefaultConnection('quota_reader');
            $loser();
            self::assertTrue($observed, 'The competing command must commit after the real consistent read.');
        } finally {
            DB::setDefaultConnection($original);
            DB::purge('quota_reader');
        }
    }
}
