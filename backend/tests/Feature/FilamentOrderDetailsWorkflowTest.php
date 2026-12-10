<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\AuditLogResource;
use App\Filament\Resources\OrderResource;
use App\Filament\Resources\OrderResource\Pages\ViewOrder;
use App\Http\Middleware\AuditAdminMutation;
use App\Http\Middleware\RequireAdminMfa;
use App\Models\AdminAuditLog;
use App\Models\Course;
use App\Models\Order;
use App\Models\OrderFinancialEvent;
use App\Models\Package;
use App\Models\StaffRole;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\FinancialProvenanceService;
use App\Services\StaffRoleService;
use App\Services\WalletService;
use App\Support\BusinessClock;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

final class FilamentOrderDetailsWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::preventStrayRequests();
        $this->withoutMiddleware(RequireAdminMfa::class);
        Filament::setCurrentPanel(Filament::getPanel('operations'));
        $this->actingAs($this->user('admin'), 'web');
    }

    public function test_saved_detail_link_redirects_and_pending_provider_has_no_manual_approval(): void
    {
        $order = $this->packageOrder(['status' => Order::STATUS_PENDING, 'financial_status' => Order::FINANCIAL_PENDING]);
        $this->get(route('admin.orders.show', $order))->assertRedirect(OrderResource::getUrl('view', ['record' => $order->id]));
        Livewire::test(ViewOrder::class, ['record' => $order->id])->assertSee('فتح صفحة الدفع لا يثبت التحصيل')
            ->assertActionHidden('settlement')->assertActionHidden('compensate')->assertActionHidden('resolve');
        self::assertFalse(OrderResource::canEdit($order));
        self::assertFalse(OrderResource::canDelete($order));
    }

    public function test_native_settlement_saves_exact_figures_once_and_rejects_a_stale_open_form(): void
    {
        $order = $this->packageOrder();
        $first = Livewire::test(ViewOrder::class, ['record' => $order->id])->mountAction('settlement');
        $stale = Livewire::test(ViewOrder::class, ['record' => $order->id])->mountAction('settlement');
        $first->setActionData($this->statement())->callMountedAction()->assertHasNoActionErrors()->assertActionHidden('settlement');
        self::assertSame('97.00', $order->fresh()->gateway_net_amount);
        self::assertSame('3.00', $order->fresh()->gateway_fee_amount);
        self::assertSame('dashboard_statement', $order->fresh()->payment_gateway_response['settlement']['source']);
        $stale->setActionData([...$this->statement(), 'net_amount' => '96.00', 'fee_amount' => '4.00'])->callMountedAction();
        self::assertSame('97.00', $order->fresh()->gateway_net_amount);
        self::assertSame('statement-test', $order->fresh()->payment_gateway_response['settlement']['provider_reference']);
    }

    public function test_invalid_net_and_test_purchase_never_turn_into_live_revenue(): void
    {
        $order = $this->packageOrder();
        Livewire::test(ViewOrder::class, ['record' => $order->id])
            ->callAction('settlement', [...$this->statement(), 'net_amount' => '80.00'])
            ->assertNotified('يجب أن يساوي الصافي الإجمالي ناقص رسوم المزود');
        self::assertNull($order->fresh()->gateway_net_amount);
        $test = $this->packageOrder(['gateway_settlement_status' => 'test_purchase']);
        Livewire::test(ViewOrder::class, ['record' => $test->id])->assertActionHidden('settlement')->assertSee('اختبار — لا يدخل في الإيراد');
    }

    public function test_order_details_keep_catalogue_amounts_out_of_confirmed_settlement(): void
    {
        $order = $this->packageOrder([
            'payment_method' => Order::PAYMENT_METHOD_APP_STORE, 'gateway_currency' => 'USD',
            'gateway_settlement_status' => 'catalog_estimate',
            'gateway_gross_amount' => 91, 'gateway_fee_amount' => 14, 'gateway_net_amount' => 77,
        ]);

        Livewire::test(ViewOrder::class, ['record' => $order->id])
            ->assertSee('تقدير الكتالوج')
            ->assertSee('بانتظار كشف التسوية')
            ->assertSee('100.00 EGP')
            ->assertDontSee('100.00 USD')
            ->assertDontSee('77.00 USD');
    }

    public function test_dashboard_audits_a_recorded_settlement_without_copying_provider_evidence(): void
    {
        $order = $this->packageOrder();
        $this->submitFinancialAction($order, 'settlement', $this->statement());
        self::assertSame('97.00', $order->fresh()->gateway_net_amount);

        $entry = $this->financialAuditEntry();
        self::assertCount(1, $entry->getExtraProperty('changes'));
        $change = $entry->getExtraProperty('changes')[0];
        self::assertSame('Order', $change['subject']);
        self::assertSame((string) $order->id, $change['id']);
        self::assertSame('updated', $change['event']);
        self::assertSame('captured', $change['old']['gateway_settlement_status']);
        self::assertNull($change['old']['gateway_net_amount']);
        self::assertSame('settled', $change['attributes']['gateway_settlement_status']);
        self::assertSame('3.00', $change['attributes']['gateway_fee_amount']);
        self::assertSame('97.00', $change['attributes']['gateway_net_amount']);
        self::assertArrayNotHasKey('payment_gateway_response', $change['attributes']);
        self::assertStringNotContainsString('statement-test', json_encode($entry->getExtraProperty('changes'), JSON_THROW_ON_ERROR));
    }

    public function test_compensation_uses_the_original_ledger_and_current_remaining_limit(): void
    {
        $student = $this->user();
        $course = Course::factory()->create(['is_coming_soon' => true]
            + (Schema::hasColumn('courses', 'tenant_id') ? ['tenant_id' => 1] : []));
        $wallet = app(WalletService::class);
        $wallet->credit($student->id, 500, 'test-credit', (string) Str::uuid());
        $debit = $wallet->debit($student->id, 500, 'course_purchase', (string) Str::uuid(), $course);
        $order = Order::query()->create(['user_id' => $student->id, 'course_id' => $course->id, 'wallet_transaction_id' => $debit->id,
            'payment_method' => Order::PAYMENT_METHOD_WALLET_COINS, 'amount' => 500, 'final_amount' => 500, 'total_coins' => 500,
            'status' => Order::STATUS_APPROVED, 'financial_status' => Order::FINANCIAL_SETTLED]);
        $note = 'تعويض عن عطل تشغيل موثق';
        $this->submitFinancialAction($order, 'compensate', ['amount' => 200, 'note' => $note]);
        $credit = WalletTransaction::query()->where('category', 'course_service_compensation')->sole();
        self::assertSame(200, $credit->amount);
        $financialEvent = OrderFinancialEvent::query()->where('order_id', $order->id)->sole();
        $audit = $this->financialAuditEntry();
        self::assertSame((int) $audit->causer_id, (int) $financialEvent->actor_id);
        $changes = array_column($audit->getExtraProperty('changes'), null, 'subject');
        self::assertArrayHasKey('WalletTransaction', $changes);
        self::assertCount(2, $audit->getExtraProperty('changes'));
        $walletChange = $changes['WalletTransaction'];
        self::assertSame((string) $credit->id, $walletChange['id']);
        self::assertSame('created', $walletChange['event']);
        self::assertSame([], $walletChange['old']);
        $walletAttributes = $walletChange['attributes'];
        ksort($walletAttributes);
        self::assertSame([
            'amount' => 200, 'category' => 'course_service_compensation',
            'direction' => WalletTransaction::DIRECTION_CREDIT, 'source_id' => $order->id, 'source_type' => Order::class,
        ], $walletAttributes);
        $change = $changes['OrderFinancialEvent'];
        self::assertSame('OrderFinancialEvent', $change['subject']);
        self::assertSame((string) $financialEvent->id, $change['id']);
        self::assertSame('created', $change['event']);
        self::assertSame([], $change['old']);
        $attributes = $change['attributes'];
        ksort($attributes);
        self::assertSame([
            'event_type' => 'course_compensation', 'order_id' => $order->id,
            'recovered_coins' => 0, 'unrecovered_coins' => 0,
        ], $attributes);
        self::assertStringNotContainsString($note, json_encode($audit->getExtraProperty('changes'), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $this->get(AuditLogResource::getUrl('view', ['record' => $audit->id]))->assertOk()
            ->assertSee('WalletTransaction #'.$credit->id)->assertSee('course_service_compensation');
        Livewire::test(ViewOrder::class, ['record' => $order->id])->callAction('compensate', ['amount' => 301, 'note' => 'تعويض يتجاوز المتبقي من الطلب'])
            ->assertHasActionErrors(['amount' => 'max']);
        self::assertSame(200, (int) WalletTransaction::query()->where('category', 'course_service_compensation')->sum('amount'));
        $this->app['auth']->forgetGuards();
        $this->withToken($student->generateApiToken())
            ->getJson('/api/v1/wallet/transactions?bucket=reward')
            ->assertOk()->assertJsonPath('data.transactions.0.category', 'course_service_compensation')
            ->assertJsonPath('data.transactions.0.label_ar', 'تعويض خدمة الكورس');
    }

    public function test_moderator_cannot_open_finance_detail(): void
    {
        $order = $this->packageOrder();
        $this->actingAs($this->user('moderator'), 'web')->get(OrderResource::getUrl('view', ['record' => $order->id]))->assertForbidden();
    }

    public function test_financial_decision_uses_the_owner_and_records_its_reference(): void
    {
        $order = $this->packageOrder(['financial_status' => Order::FINANCIAL_REVIEW_REQUIRED]);
        $credit = app(WalletService::class)->credit($order->user_id, 500, 'package_purchase', (string) Str::uuid(), $order, [], WalletTransaction::BUCKET_PAID);
        app(FinancialProvenanceService::class)->recordPaidPackageCredit($order, $credit);
        $note = 'إعفاء موثق بمرجع مراجعة داخلي';
        $this->submitFinancialAction($order, 'resolve', ['resolution' => 'waived', 'note' => $note]);
        self::assertSame(Order::FINANCIAL_REVERSED, $order->fresh()->financial_status);
        $event = OrderFinancialEvent::query()->where('order_id', $order->id)->sole();
        self::assertSame('resolution_waived', $event->event_type);
        self::assertSame($note, $event->reason);
        $audit = $this->financialAuditEntry();
        self::assertSame((int) $audit->causer_id, (int) $event->actor_id);
        $changes = array_column($audit->getExtraProperty('changes'), null, 'subject');
        self::assertSame((string) $order->id, $changes['Order']['id']);
        self::assertSame(Order::FINANCIAL_REVIEW_REQUIRED, $changes['Order']['old']['financial_status']);
        self::assertSame(Order::FINANCIAL_REVERSED, $changes['Order']['attributes']['financial_status']);
        self::assertSame((string) $event->id, $changes['OrderFinancialEvent']['id']);
        self::assertSame('resolution_waived', $changes['OrderFinancialEvent']['attributes']['event_type']);
        self::assertStringNotContainsString($note, json_encode($audit->getExtraProperty('changes'), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    public function test_read_only_finance_staff_never_get_write_actions(): void
    {
        $owner = auth('web')->user();
        $reader = $this->user('admin');
        $roles = app(StaffRoleService::class);
        $roles->seedDefaults();
        $role = StaffRole::findOrCreate('financial_reader_test', 'web');
        $role->syncPermissions(['finance.read']);
        $roles->assign($owner, $reader->id, [(int) $role->id]);
        $this->actingAs($reader, 'web');
        Livewire::test(ViewOrder::class, ['record' => $this->packageOrder()->id])
            ->assertActionHidden('settlement')->assertActionHidden('compensate')->assertActionHidden('resolve');
    }

    private function statement(): array
    {
        return ['gross_amount' => '100.00', 'fee_amount' => '3.00', 'net_amount' => '97.00', 'currency' => 'EGP',
            'settled_at' => BusinessClock::now()->subHour()->format('Y-m-d H:i:s'), 'provider_reference' => 'statement-test'];
    }

    private function submitFinancialAction(Order $order, string $action, array $data): void
    {
        $page = $this->get(OrderResource::getUrl('view', ['record' => $order->id]))->assertOk();
        $document = new \DOMDocument;
        @$document->loadHTML('<?xml encoding="utf-8" ?>'.$page->getContent());
        $snapshot = null;
        foreach ((new \DOMXPath($document))->query('//*[@*[name() = "wire:snapshot"]]') as $element) {
            $candidate = $element->getAttribute('wire:snapshot');
            $state = json_decode($candidate, true, flags: JSON_THROW_ON_ERROR);
            if (isset($state['data']['record'], $state['data']['mountedActions'])) {
                $snapshot = $candidate;
                break;
            }
        }
        self::assertNotNull($snapshot);
        $call = fn (string $snapshot, string $method, array $params, array $updates = []) => $this->postJson(
            app('livewire')->getUpdateUri(),
            ['components' => [[
                'snapshot' => $snapshot, 'updates' => $updates,
                'calls' => [['path' => '', 'method' => $method, 'params' => $params]],
            ]]],
            ['X-Livewire' => 'true'],
        )->assertOk();
        $mounted = $call($snapshot, 'mountAction', [$action])->json('components.0.snapshot');
        $updates = [];
        foreach ($data as $field => $value) {
            $updates['mountedActions.0.data.'.$field] = $value;
        }
        $call($mounted, 'callMountedAction', [], $updates);
    }

    private function financialAuditEntry(): AdminAuditLog
    {
        $entries = AdminAuditLog::query()->where('event', AuditAdminMutation::LIVEWIRE_ROUTE)->get();
        self::assertCount(1, $entries);
        $entry = $entries->sole();
        self::assertSame((int) auth('web')->id(), (int) $entry->causer_id);

        return $entry;
    }

    private function packageOrder(array $overrides = []): Order
    {
        $package = Package::query()->create(['name_ar' => 'حزمة اختبار التفاصيل', 'name_en' => 'Details', 'price' => 100, 'coins' => 500]);

        return Order::query()->create([...['user_id' => $this->user()->id, 'package_id' => $package->id, 'package_coins' => 500,
            'order_ref' => (string) Str::uuid(), 'payment_method' => Order::PAYMENT_METHOD_KASHIER, 'amount' => 100, 'final_amount' => 100,
            'gateway_gross_amount' => 100, 'gateway_currency' => 'EGP', 'gateway_settlement_status' => 'captured',
            'status' => Order::STATUS_APPROVED, 'financial_status' => Order::FINANCIAL_SETTLED, 'approved_at' => now()], ...$overrides]);
    }

    private function user(string $role = 'client'): User
    {
        return User::query()->forceCreate(['name' => 'Order '.$role, 'email' => Str::uuid().'@order-details.test', 'role' => $role, 'active' => true]);
    }
}
