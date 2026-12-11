<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\OrderResource;
use App\Filament\Resources\OrderResource\Pages\ListOrders;
use App\Filament\Resources\PackageResource;
use App\Filament\Resources\PackageResource\Pages\ViewPackage;
use App\Filament\Resources\PackageResource\RelationManagers\OrdersRelationManager;
use App\Http\Middleware\RequireAdminMfa;
use App\Models\Course;
use App\Models\Order;
use App\Models\Package;
use App\Models\User;
use App\Services\AdminPaymentOperationsReadService;
use App\Services\KashierGatewayEvidenceService;
use App\Services\KashierOrderSettlementService;
use App\Services\OrderLifecycleService;
use App\Services\ProductSchemaReadiness;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Tests\TestCase;

final class AdminPaymentOperationsContractTest extends TestCase
{
    use RefreshDatabase;

    private const STATES = ['created', 'pending', 'paid', 'failed', 'expired', 'cancelled'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(RequireAdminMfa::class);
        Filament::setCurrentPanel(Filament::getPanel('operations'));
    }

    public function test_dashboard_offers_and_accepts_only_the_canonical_operation_states(): void
    {
        $admin = $this->admin();
        [$user, $package] = $this->fixtures();
        $paid = $this->order($user, $package, [
            'status' => Order::STATUS_APPROVED,
            'financial_status' => Order::FINANCIAL_SETTLED,
            'approved_at' => now(),
        ]);

        $this->actingAs($admin, 'web');
        $page = Livewire::test(ListOrders::class);
        $stateField = collect($page->instance()->getTableFiltersForm()->getFlatFields())->first(fn ($field) => $field->getName() === 'state');
        self::assertSame(self::STATES, array_keys($stateField->getOptions()));

        foreach (self::STATES as $state) {
            $this->actingAs($admin, 'web')
                ->get(route('admin.orders.index', ['state' => $state]))
                ->assertRedirect(OrderResource::listUrl(['state' => $state]));
            $page->filterTable('criteria', ['state' => $state]);
            $orders = $page->instance()->getTableRecords();
            foreach ($orders as $order) {
                // Only the read owner decorates orders with an operation state.
                self::assertSame($state, $order->payment_operation_state);
            }
            self::assertSame($state === 'paid', in_array($paid->id, $orders->getCollection()->modelKeys(), true));
        }

        $this->actingAs($admin, 'web')
            ->from(route('admin.orders.index'))
            ->get(route('admin.orders.index', ['state' => Order::STATUS_APPROVED]))
            ->assertRedirect(route('admin.orders.index'))
            ->assertSessionHasErrors('state');
    }

    public function test_dashboard_pages_orders_in_25s_with_their_relations_loaded(): void
    {
        $admin = $this->admin();
        [$user, $package] = $this->fixtures();
        for ($i = 0; $i < 26; $i++) {
            $this->order($user, $package, []);
        }

        $this->actingAs($admin, 'web')->get(route('admin.orders.index'))->assertRedirect(OrderResource::listUrl());
        $orders = Livewire::test(ListOrders::class)->instance()->getTableRecords();

        self::assertSame(25, $orders->perPage());
        self::assertCount(25, $orders->items());
        self::assertSame(26, $orders->total());
        foreach (['user', 'course', 'package'] as $relation) {
            self::assertTrue($orders->first()->relationLoaded($relation), $relation);
        }
    }

    public function test_dashboard_filters_honor_the_first_provider_array_entry(): void
    {
        $admin = $this->admin();
        [$user, $package] = $this->fixtures();
        $authorized = $this->order($user, $package, [
            'checkout_expires_at' => now()->subMinute(),
            'payment_gateway_response' => [
                'response' => ['data' => [['paymentStatus' => 'AUTHORIZED']]],
                'status' => 'EXPIRED',
            ],
        ]);
        $expired = $this->order($user, $package, [
            'checkout_expires_at' => now()->addMinute(),
            'payment_gateway_response' => [
                'response' => ['data' => [['payment_status' => 'EXPIRED']]],
            ],
        ]);
        $this->actingAs($admin, 'web');
        $page = Livewire::test(ListOrders::class);
        $page->filterTable('criteria', ['state' => 'expired'])
            ->assertCanSeeTableRecords([$expired])
            ->assertCanNotSeeTableRecords([$authorized]);
        $page->filterTable('criteria', ['state' => 'pending'])
            ->assertCanSeeTableRecords([$authorized])
            ->assertCanNotSeeTableRecords([$expired]);
    }

    public function test_dashboard_keeps_verified_kashier_capture_review_pending_after_checkout_expiry(): void
    {
        [$user, $package] = $this->fixtures();
        $course = Course::factory()->create(['tenant_id' => 1]);
        $order = $this->order($user, $package, [
            'order_ref' => 'CRS-DASHBOARD-REVIEW',
            'course_id' => $course->id,
            'package_id' => null,
            'checkout_expires_at' => now()->subMinute(),
        ]);
        $review = app(KashierOrderSettlementService::class)->fulfillOrder($order, null, [
            'verified_via' => 'kashier_api_course_checkout',
            'kashier_api_response' => ['response' => [
                'paymentStatus' => 'CAPTURED', 'merchantOrderId' => $order->order_ref,
                'amount' => '100.00', 'currency' => 'EGP',
            ]],
        ]);
        self::assertSame(Order::FINANCIAL_REVIEW_REQUIRED, $review->financial_status);
        self::assertNull($review->transaction_id);
        $evidence = $review->payment_gateway_response;
        self::assertSame('CAPTURED', $evidence[KashierGatewayEvidenceService::STATUS_KEY] ?? null);

        $legacy = $evidence;
        unset($legacy[KashierGatewayEvidenceService::STATUS_KEY]);
        DB::table('orders')->where('id', $order->id)->update([
            'payment_gateway_response' => json_encode($legacy, JSON_THROW_ON_ERROR),
        ]);
        $backfill = require app(ProductSchemaReadiness::class)->releaseMigrationFiles()['2026_12_10_000002_refresh_kashier_evidence_status'];
        $backfill->up();
        $backfill->up();
        self::assertSame($evidence, $order->fresh()->payment_gateway_response);
        self::assertSame(Order::FINANCIAL_REVIEW_REQUIRED, $order->fresh()->financial_status);
        self::assertNull($order->fresh()->transaction_id);

        $this->actingAs($this->admin(), 'web');
        $page = Livewire::test(ListOrders::class);
        $page->filterTable('criteria', ['state' => 'expired'])->assertCanNotSeeTableRecords([$order]);
        $page->filterTable('criteria', ['state' => 'pending'])->assertCanSeeTableRecords([$order]);
        $row = $page->instance()->getTableRecords()->getCollection()->sole();
        self::assertSame('pending', $row->payment_operation_state);
        self::assertSame('CAPTURED', $row->provider_evidence_status);
    }

    public function test_student_filter_keeps_matching_historical_orders_in_the_table_report_and_export(): void
    {
        $admin = $this->admin();
        [$student, $package] = $this->fixtures();
        $student->forceFill(['email' => 'learner-active@orders.example.test'])->save();
        $erased = User::query()->forceCreate([
            'name' => 'Former learner', 'email' => 'learner-closed@orders.example.test',
            'role' => 'client', 'active' => true,
        ]);
        [$unrelated] = $this->fixtures();
        $currentOrder = $this->order($student, $package, []);
        $historicalOrder = $this->order($erased, $package, []);
        $otherOrder = $this->order($unrelated, $package, []);
        $erased->forceFill(['deleted_at' => now()])->save();

        $filters = ['user_search' => '@orders.example.test'];
        $this->actingAs($admin, 'web');
        Livewire::test(ListOrders::class)
            ->filterTable('criteria', $filters)
            ->assertCanSeeTableRecords([$currentOrder, $historicalOrder])
            ->assertCanNotSeeTableRecords([$otherOrder]);
        $read = app(AdminPaymentOperationsReadService::class);
        self::assertSame(2, $read->report($filters)['stats']['total']);
        $exported = [];
        $read->eachForExport($filters, static function (Order $order) use (&$exported): void {
            $exported[] = $order->id;
        });
        self::assertSame([$currentOrder->id, $historicalOrder->id], $exported);
    }

    public function test_provider_orders_have_no_manual_status_or_bulk_backdoor(): void
    {
        $orderWrites = [];
        $backdoors = [];
        foreach (Route::getRoutes() as $route) {
            /** @var RoutingRoute $route */
            $name = (string) $route->getName();
            if (str_starts_with($name, 'admin.bills.') || str_starts_with($name, 'admin.payment-methods.')
                || (str_contains($route->uri(), 'orders')
                    && (str_contains($route->uri(), 'bulk-status') || str_contains($route->uri(), 'update-status')))) {
                $backdoors[] = $route->uri();
            }
            if (str_starts_with($route->uri(), 'dashboard/orders')
                && array_diff($route->methods(), ['GET', 'HEAD']) !== []) {
                $orderWrites[] = $name;
            }
        }
        self::assertSame([], $backdoors);
        self::assertSame([], $orderWrites);

        $admin = $this->admin();
        [$user, $package] = $this->fixtures();
        $pending = $this->order($user, $package, []);
        foreach (['put', 'patch'] as $method) {
            $this->actingAs($admin, 'web')
                ->{$method}('/dashboard/orders/'.$pending->id, ['status' => Order::STATUS_APPROVED])
                ->assertStatus(405);
        }
        $this->actingAs($admin, 'web')->get(route('admin.orders.index'))->assertRedirect(OrderResource::listUrl());
        self::assertFalse(OrderResource::canCreate());
        self::assertFalse(OrderResource::canEdit($pending));
        self::assertFalse(OrderResource::canDelete($pending));
        self::assertFalse(OrderResource::canDeleteAny());
        self::assertSame(Order::STATUS_PENDING, $pending->fresh()->status);

        $closed = $this->order($user, $package, [
            'payment_method' => Order::PAYMENT_METHOD_ONLINE,
            'status' => Order::STATUS_CANCELLED,
        ]);
        try {
            app(OrderLifecycleService::class)->approve($closed, $admin->id);
            self::fail('An administrator must not approve a closed order.');
        } catch (\DomainException $exception) {
            self::assertSame('Only a pending manual order can be approved by an administrator.', $exception->getMessage());
        }
        self::assertSame(Order::STATUS_CANCELLED, $closed->fresh()->status);
        self::assertSame(0, (int) $user->fresh()->wallet_coins);
    }

    public function test_package_history_is_rendered_from_orders_with_channel_and_net(): void
    {
        $admin = $this->admin();
        [$user, $package] = $this->fixtures();
        $settled = $this->order($user, $package, [
            'status' => Order::STATUS_APPROVED,
            'financial_status' => Order::FINANCIAL_SETTLED,
            'approved_at' => now(),
            'gateway_gross_amount' => 100,
            'gateway_fee_amount' => 4.5,
            'gateway_net_amount' => 95.5,
        ]);
        $awaiting = $this->order($user, $package, ['order_ref' => 'PKG-AWAITING']);
        [, $otherPackage] = $this->fixtures();
        $foreign = $this->order($user, $otherPackage, []);

        $this->actingAs($admin, 'web')
            ->get(route('admin.packages.show', $package))
            ->assertRedirect(PackageResource::getUrl('view', ['record' => $package->id]));
        $page = Livewire::test(OrdersRelationManager::class, ['ownerRecord' => $package, 'pageClass' => ViewPackage::class])
            ->assertCanSeeTableRecords([$settled, $awaiting])->assertCanNotSeeTableRecords([$foreign])
            ->assertSee('95.50 EGP')->assertSee('بانتظار التسوية');
        self::assertEqualsCanonicalizing([$settled->id, $awaiting->id], $page->instance()->getTableRecords()->getCollection()->modelKeys());
    }

    private function admin(): User
    {
        return User::query()->forceCreate([
            'name' => 'Payments Admin', 'email' => 'payments-admin@rokn.test', 'role' => 'admin', 'active' => true,
        ]);
    }

    /** @return array{User, Package} */
    private function fixtures(): array
    {
        $user = User::query()->forceCreate([
            'name' => 'Payments Student',
            'email' => 'payments-student-'.uniqid().'@rokn.test',
            'role' => 'client',
            'active' => true,
        ]);
        $package = Package::query()->create([
            'name_ar' => 'باقة الدفع', 'name_en' => 'Payments package', 'price' => 100, 'coins' => 500,
        ]);

        return [$user, $package];
    }

    /** @param array<string, mixed> $overrides */
    private function order(User $user, Package $package, array $overrides): Order
    {
        return Order::query()->create(array_merge([
            'user_id' => $user->id,
            'package_id' => $package->id,
            'package_coins' => $package->coins,
            'payment_method' => Order::PAYMENT_METHOD_KASHIER,
            'order_ref' => 'PKG-'.uniqid(),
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
