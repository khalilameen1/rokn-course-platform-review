<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\OrderResource;
use App\Http\Middleware\RequireAdminMfa;
use App\Models\Course;
use App\Models\Order;
use App\Models\Package;
use App\Models\User;
use App\Services\AdminPaymentOperationsReadService;
use App\Services\PaymentChannelReportService;
use App\Services\ProductSchemaReadiness;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class AdminPaymentOperationsReadServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_zero_search_matches_the_same_orders_in_the_table_report_and_export(): void
    {
        [$user, $package] = $this->fixtures();
        $user->forceFill(['phone' => null, 'email' => 'buyer@rokn.test'])->save();
        $match = $this->packageOrder($user, $package, ['order_ref' => 'SALE-0']);
        $this->packageOrder($user, $package, ['order_ref' => 'SALE-A']);
        $read = app(AdminPaymentOperationsReadService::class);
        $query = $read->ordersQuery();
        $read->applySearch($query, '0');
        self::assertSame([$match->id], $query->pluck('orders.id')->all());
        self::assertSame(1, $read->report(['search' => '0'])['stats']['total']);
        $ids = [];
        $read->eachForExport(['search' => '0'], function (Order $order) use (&$ids): void {
            $ids[] = $order->id;
        });
        self::assertSame([$match->id], $ids);
    }

    public function test_paid_state_only_contains_financially_effective_orders(): void
    {
        [$user, $package] = $this->fixtures();
        $paid = $this->packageOrder($user, $package, [
            'order_ref' => 'READ-PAID',
            'status' => Order::STATUS_APPROVED,
            'financial_status' => Order::FINANCIAL_SETTLED,
            'approved_at' => now(),
            'payment_gateway_response' => ['paymentStatus' => 'EXPIRED'],
        ]);
        $refunded = $this->packageOrder($user, $package, [
            'order_ref' => 'READ-REFUNDED',
            'status' => Order::STATUS_APPROVED,
            'financial_status' => Order::FINANCIAL_REFUNDED,
            'approved_at' => now()->subMinute(),
            'reversed_at' => now(),
            'payment_gateway_response' => ['paymentStatus' => 'EXPIRED'],
        ]);
        $cancelled = $this->packageOrder($user, $package, [
            'order_ref' => 'READ-CANCELLED-EXPIRED',
            'status' => Order::STATUS_CANCELLED,
            'payment_gateway_response' => ['paymentStatus' => 'EXPIRED'],
        ]);

        $read = app(AdminPaymentOperationsReadService::class);
        $paidPage = $read->index(['state' => 'paid']);
        self::assertSame([$paid->id], $paidPage['orders']->getCollection()->modelKeys());
        self::assertSame('paid', $paidPage['orders']->first()->payment_operation_state);

        $closedPage = $read->index(['state' => 'cancelled']);
        self::assertSame([$refunded->id], $closedPage['orders']->getCollection()->modelKeys());
        foreach ($closedPage['orders'] as $closedOrder) {
            self::assertSame('cancelled', $closedOrder->payment_operation_state);
            self::assertSame('أُغلقت العملية', $closedOrder->payment_operation_label);
        }

        $expiredOrders = $read->index(['state' => 'expired'])['orders']->getCollection();
        $expiredIds = $expiredOrders->modelKeys();
        self::assertNotContains($paid->id, $expiredIds);
        self::assertNotContains($refunded->id, $expiredIds);
        self::assertContains($cancelled->id, $expiredIds);
        self::assertSame(
            'expired',
            $expiredOrders->firstWhere('id', $cancelled->id)?->payment_operation_state
        );

        $admin = User::query()->forceCreate([
            'name' => 'Finance Admin',
            'email' => 'finance-admin@rokn.test',
            'role' => 'admin',
            'active' => true,
        ]);
        $this->withoutMiddleware(RequireAdminMfa::class);
        $this->actingAs($admin, 'web')
            ->get(OrderResource::getUrl('view', ['record' => $refunded->id]))
            ->assertOk()
            ->assertSee('مسترد')
            ->assertDontSee('توثيق التسوية');
    }

    public function test_local_expiry_does_not_hide_an_authorized_provider_attempt(): void
    {
        [$user, $package] = $this->fixtures();
        $active = $this->packageOrder($user, $package, [
            'order_ref' => 'READ-ACTIVE',
            'final_amount' => 100,
            'checkout_expires_at' => now()->addMinutes(10),
        ]);
        $expired = $this->packageOrder($user, $package, [
            'order_ref' => 'READ-EXPIRED',
            'final_amount' => 200,
            'checkout_expires_at' => now()->subMinute(),
        ]);
        $authorized = $this->packageOrder($user, $package, [
            'order_ref' => 'READ-AUTHORIZED',
            'final_amount' => 300,
            'checkout_expires_at' => now()->subMinute(),
            'payment_gateway_response' => [
                'response' => ['status' => 'EXPIRED', 'paymentStatus' => 'AUTHORIZED'],
                'paymentStatus' => 'UNPAID',
            ],
        ]);
        $providerExpiredBeforeDeadline = $this->packageOrder($user, $package, [
            'order_ref' => 'READ-PROVIDER-EXPIRED-EARLY',
            'final_amount' => 500,
            'checkout_expires_at' => now()->addMinutes(10),
            'payment_gateway_response' => [
                'response' => ['paymentStatus' => 'EXPIRED'],
            ],
        ]);
        $providerPending = $this->packageOrder($user, $package, [
            'order_ref' => 'READ-PROVIDER-PENDING',
            'final_amount' => 400,
            'checkout_expires_at' => now()->subMinute(),
            'payment_gateway_response' => [
                'response' => ['status' => 'SUCCESS', 'paymentStatus' => 'UNPAID'],
            ],
        ]);

        $read = app(AdminPaymentOperationsReadService::class);
        $summary = app(PaymentChannelReportService::class)->pendingCheckoutSummary(
            $read->openProviderCheckouts()
        );

        self::assertSame(2, $summary['count']);
        self::assertSame(400.0, $summary['egp_amount']);

        $pendingOrders = $read->index(['state' => 'pending'])['orders']->getCollection();
        $pendingIds = $pendingOrders->modelKeys();
        self::assertContains($authorized->id, $pendingIds);
        self::assertSame(
            'pending',
            $pendingOrders->firstWhere('id', $authorized->id)?->payment_operation_state
        );
        self::assertNotContains($expired->id, $pendingIds);
        self::assertNotContains($providerPending->id, $pendingIds);
        self::assertNotContains($providerExpiredBeforeDeadline->id, $pendingIds);

        $expiredOrders = $read->index(['state' => 'expired'])['orders']->getCollection();
        $expiredIds = $expiredOrders->modelKeys();
        self::assertContains($expired->id, $expiredIds);
        self::assertContains($providerPending->id, $expiredIds);
        self::assertContains($providerExpiredBeforeDeadline->id, $expiredIds);
        self::assertSame(
            'expired',
            $expiredOrders->firstWhere('id', $providerExpiredBeforeDeadline->id)?->payment_operation_state
        );
        self::assertNotContains($active->id, $expiredIds);
        self::assertNotContains($authorized->id, $expiredIds);
    }

    public function test_a_decline_in_transaction_history_matches_the_failed_filter_for_old_and_new_orders(): void
    {
        [$user, $package] = $this->fixtures();
        $decline = ['response' => ['transactions' => [['operation' => 'PAY', 'status' => 'DECLINED']]]];
        $order = $this->packageOrder($user, $package, ['status' => Order::STATUS_CANCELLED, 'payment_gateway_response' => $decline]);
        $read = app(AdminPaymentOperationsReadService::class);
        $failed = fn () => $read->index(['state' => 'failed'])['orders']->getCollection()->firstWhere('id', $order->id);
        self::assertSame('failed', $failed()?->payment_operation_state);
        DB::table('orders')->where('id', $order->id)->update([
            'payment_gateway_response' => json_encode($decline, JSON_THROW_ON_ERROR),
        ]);
        (require app(ProductSchemaReadiness::class)->releaseMigrationFiles()['2026_12_06_000001_index_kashier_evidence_status'])->up();
        self::assertSame('failed', $failed()?->payment_operation_state);
        self::assertNotContains($order->id, $read->index(['state' => 'cancelled'])['orders']->getCollection()->modelKeys());
    }

    public function test_order_state_pending_summary_and_expired_export_share_the_deadline_second(): void
    {
        $this->travelTo(now()->startOfSecond());
        [$user, $package] = $this->fixtures();
        $deadline = now();
        $issued = $this->packageOrder($user, $package, ['checkout_expires_at' => $deadline]);
        $legacy = $this->packageOrder($user, $package, ['checkout_expires_at' => null]);
        DB::table('orders')->where('id', $legacy->id)->update([
            'created_at' => $deadline->copy()->subMinutes(Order::KASHIER_CHECKOUT_TTL_MINUTES),
        ]);
        $read = app(AdminPaymentOperationsReadService::class);
        $ids = [$issued->id, $legacy->id];
        self::assertSame(['created', 'created'], $read->index([])['orders']->getCollection()->pluck('payment_operation_state')->all());
        self::assertEqualsCanonicalizing($ids, $read->openProviderCheckouts()->pluck('id')->all());
        self::assertSame(0, $read->report(['state' => 'expired'])['stats']['total']);

        $this->travelTo($deadline->copy()->addMilliseconds(500));
        self::assertSame(['created', 'created'], $read->index([])['orders']->getCollection()->pluck('payment_operation_state')->all());
        self::assertSame(0, $read->report(['state' => 'expired'])['stats']['total']);

        $this->travelTo($deadline->copy()->addSecond());
        $table = $read->index(['state' => 'expired'])['orders']->getCollection();
        self::assertEqualsCanonicalizing($ids, $table->modelKeys());
        self::assertSame(['expired', 'expired'], $table->pluck('payment_operation_state')->all());
        self::assertSame(2, $read->report(['state' => 'expired'])['stats']['total']);
        $exported = [];
        $read->eachForExport(['state' => 'expired'], static function (Order $order) use (&$exported): void {
            $exported[$order->id] = $order->payment_operation_state;
        });
        self::assertEqualsCanonicalizing($ids, array_keys($exported));
        self::assertSame(['expired', 'expired'], array_values($exported));
        self::assertSame(0, $read->openProviderCheckouts()->count());
    }

    public function test_legacy_fallback_expires_only_kashier_topups_without_a_stored_deadline(): void
    {
        [$user, $package] = $this->fixtures();
        $course = Course::factory()->create(['tenant_id' => 1]);
        $direct = ['package_id' => null, 'course_id' => $course->id];
        $this->travel(-1)->days();
        $legacyPackage = $this->packageOrder($user, $package, ['checkout_expires_at' => null]);
        $noDeadline = $this->packageOrder($user, $package, $direct + ['checkout_expires_at' => null]);
        $this->travelBack();
        $withDeadline = $this->packageOrder($user, $package, $direct + ['checkout_expires_at' => now()->subHour()]);
        $missingCreationTime = $this->packageOrder($user, $package, ['checkout_expires_at' => null]);
        DB::table('orders')->where('id', $missingCreationTime->id)->update(['created_at' => null]);

        $read = app(AdminPaymentOperationsReadService::class);
        $expired = $read->index(['state' => 'expired'])['orders']->getCollection();
        self::assertEqualsCanonicalizing([$legacyPackage->id, $withDeadline->id], $expired->modelKeys());
        $created = $read->index(['state' => 'created'])['orders']->getCollection();
        $openIds = [$noDeadline->id, $missingCreationTime->id];
        self::assertEqualsCanonicalizing($openIds, $created->modelKeys());
        self::assertSame(['created', 'created'], $created->pluck('payment_operation_state')->all());
        self::assertEqualsCanonicalizing($openIds, $read->openProviderCheckouts()->pluck('id')->all());
    }

    /** @return array{User, Package} */
    private function fixtures(): array
    {
        $user = User::query()->forceCreate([
            'name' => 'Finance Student',
            'email' => 'finance-student-'.uniqid().'@rokn.test',
            'role' => 'client',
            'active' => true,
        ]);
        $package = Package::query()->create([
            'name_ar' => 'باقة مالية',
            'name_en' => 'Finance package',
            'price' => 400,
            'coins' => 500,
        ]);

        return [$user, $package];
    }

    /** @param array<string, mixed> $overrides */
    private function packageOrder(User $user, Package $package, array $overrides): Order
    {
        return Order::query()->create(array_merge([
            'user_id' => $user->id,
            'package_id' => $package->id,
            'package_coins' => $package->coins,
            'payment_method' => Order::PAYMENT_METHOD_KASHIER,
            'order_ref' => 'READ-'.uniqid(),
            'amount' => 100,
            'discount_amount' => 0,
            'final_amount' => 100,
            'gateway_currency' => 'EGP',
            'total_coins' => $package->coins,
            'status' => Order::STATUS_PENDING,
            'financial_status' => Order::FINANCIAL_PENDING,
        ], $overrides));
    }
}
