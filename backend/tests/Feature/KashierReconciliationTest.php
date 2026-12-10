<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\OperationalIncident;
use App\Models\Order;
use App\Models\Package;
use App\Models\PaymentReconciliationCheckpoint;
use App\Models\PaymentReconciliationFinding;
use App\Models\User;
use App\Services\KashierCheckoutFlowService;
use App\Services\KashierGatewayEvidenceService;
use App\Services\KashierOrderSettlementService;
use App\Services\KashierReconciliationService;
use App\Services\OperationalRuntimeService;
use App\Services\PaymentReconciliationReviewService;
use App\Services\StudentNotificationService;
use App\Support\PaymentFindingEditorVersion;
use Illuminate\Console\Command;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

final class KashierReconciliationTest extends TestCase
{
    public function test_reconciliation_uses_the_payment_transaction_not_the_3ds_check(): void
    {
        $response = [
            'response' => [
                'status' => 'CAPTURED',
                'transactions' => [
                    [
                        'status' => 'SUCCESS',
                        'operation' => '3dsecure_verify',
                        'transactionId' => 'TX-3DS-CHECK',
                    ],
                    [
                        'status' => 'SUCCESS',
                        'operation' => 'pay',
                        'transactionId' => 'TX-ACTUAL-PAYMENT',
                    ],
                ],
            ],
        ];

        self::assertSame(
            'TX-ACTUAL-PAYMENT',
            app(KashierGatewayEvidenceService::class)->transactionId($response)
        );
    }

    use RefreshDatabase;

    private User $user;

    private Package $package;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'kashier.mode' => 'test',
            'kashier.test.api_key' => 'test-api-key-not-a-secret',
            'kashier.test.secret_key' => 'test-dashboard-key-not-a-secret',
            'kashier.test.mid' => 'MID-TEST-000',
        ]);
        $this->user = User::query()->forceCreate([
            'name' => 'Reconciliation Student',
            'name_ar' => 'طالب التسوية',
            'name_en' => 'Reconciliation Student',
            'email' => 'reconciliation@rokn.test',
            'phone' => '01000000001',
            'role' => 'client',
            'active' => true,
            'wallet_coins' => 0,
            'wallet_purchased_coins' => 0,
            'wallet_reward_coins' => 0,
        ]);
        $this->package = Package::query()->create([
            'name_ar' => 'باقة الاختبار',
            'name_en' => 'Test package',
            'price' => 150,
            'coins' => 500,
        ]);
        $this->mock(StudentNotificationService::class, function ($mock): void {
            $mock->shouldReceive('notifyUser')->andReturnNull()->byDefault();
        });
        Queue::fake();
        Http::preventStrayRequests();
    }

    public function test_scheduled_reconciliation_fulfils_a_verified_capture_once(): void
    {
        $order = $this->pendingOrder('PKG-RECON-CAPTURE');
        Http::fake($this->providerResponse($order, 'CAPTURED', 'TXN-RECON-CAPTURE'));

        $first = app(KashierReconciliationService::class)->reconcile(100);
        $second = app(KashierReconciliationService::class)->reconcile(100, true);

        self::assertSame(1, $first['fulfilled']);
        self::assertSame(1, $second['consistent']);
        Http::assertSent(static fn ($request): bool => $request->hasHeader(
            'Authorization',
            'test-dashboard-key-not-a-secret'
        )
        );
        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'status' => Order::STATUS_APPROVED,
            'financial_status' => Order::FINANCIAL_SETTLED,
            'transaction_id' => 'TXN-RECON-CAPTURE',
        ]);
        self::assertSame(500, (int) $this->user->fresh()->wallet_purchased_coins);
        self::assertSame(1, DB::table('wallet_transactions')->where('category', 'package_purchase')->count());
        self::assertSame(0, PaymentReconciliationFinding::query()->count());
        self::assertSame($order->id, PaymentReconciliationCheckpoint::query()->value('cursor_order_id'));
    }

    public function test_capture_retry_clears_the_outage_but_keeps_the_overlapping_payment_visible(): void
    {
        $older = $this->pendingOrder('PKG-OLDER-RECON-CAPTURE');
        $newer = $this->pendingOrder('PKG-NEWER-RECON-CAPTURE');
        $settlement = app(KashierOrderSettlementService::class);
        $settlement->cancelPendingOrder($older, []);
        $settlement->fulfillOrder($newer, 'TXN-NEWER-CAPTURE', $this->providerPayload($newer, 'CAPTURED', 'TXN-NEWER-CAPTURE'));
        Http::fake([
            'https://test-api.kashier.io/*'.$older->order_ref => Http::sequence()
                ->push([], 503)
                ->push(['response' => []])
                ->push($this->providerPayload($older, 'CAPTURED', 'TXN-OLDER-CAPTURE'))
                ->push($this->providerPayload($older, 'CAPTURED', 'TXN-OLDER-CAPTURE')),
            ...$this->providerResponse($newer, 'CAPTURED', 'TXN-NEWER-CAPTURE'),
        ]);
        $reconciliation = app(KashierReconciliationService::class);
        $reconciliation->reconcile(100, true);
        $reconciliation->reconcile(100, true);
        $missingStatus = PaymentReconciliationFinding::query()->where('order_id', $older->id)
            ->where('kind', 'provider_status_missing')->sole();
        app(PaymentReconciliationReviewService::class)->transition(
            $missingStatus->id,
            PaymentReconciliationFinding::STATE_IGNORED,
            'Reviewed by finance.',
            PaymentFindingEditorVersion::for($missingStatus),
            $this->user->id
        );

        $reconciliation->reconcile(100, true);
        $reconciliation->reconcile(100, true);

        $findings = PaymentReconciliationFinding::query()->where('order_id', $older->id)->get()->keyBy('kind');
        self::assertSame(PaymentReconciliationFinding::STATE_RESOLVED, $findings['provider_unavailable']->state);
        self::assertNull($findings['provider_unavailable']->resolved_by);
        self::assertSame(PaymentReconciliationFinding::STATE_IGNORED, $findings['provider_status_missing']->state);
        self::assertSame('Reviewed by finance.', $findings['provider_status_missing']->resolution_note);
        self::assertSame(PaymentReconciliationFinding::STATE_OPEN, $findings['late_capture_overlaps_newer_payment']->state);
        self::assertSame($newer->id, $findings['late_capture_overlaps_newer_payment']->evidence['overlapping_order_id']);
        self::assertSame(1000, (int) $this->user->refresh()->wallet_purchased_coins);
        self::assertSame(2, DB::table('wallet_transactions')->where('category', 'package_purchase')->count());
    }

    public function test_expired_checkout_missing_at_provider_is_closed_without_credit(): void
    {
        $order = $this->pendingOrder('PKG-RECON-ABANDONED');
        DB::table('orders')->where('id', $order->id)->update([
            'checkout_expires_at' => now()->subMinute(),
        ]);
        $order->refresh();
        Http::fake([
            'https://test-api.kashier.io/*' => Http::response([], 404),
        ]);

        $result = app(KashierReconciliationService::class)->reconcile(100);

        self::assertSame(1, $result['consistent']);
        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'status' => Order::STATUS_CANCELLED,
            'financial_status' => Order::FINANCIAL_CANCELLED,
            'transaction_id' => null,
        ]);
        self::assertSame(0, (int) $this->user->fresh()->wallet_coins);
        self::assertSame(0, DB::table('wallet_transactions')->count());
    }

    public function test_active_checkout_missing_at_provider_remains_open_without_credit(): void
    {
        $order = $this->pendingOrder('PKG-RECON-NOT-OPENED');
        Http::fake([
            'https://test-api.kashier.io/*' => Http::response([], 404),
        ]);

        $result = app(KashierReconciliationService::class)->reconcile(100);

        self::assertSame(1, $result['consistent']);
        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'status' => Order::STATUS_PENDING,
            'financial_status' => Order::FINANCIAL_PENDING,
            'transaction_id' => null,
        ]);
        self::assertSame(0, (int) $this->user->fresh()->wallet_coins);
        self::assertSame(0, DB::table('wallet_transactions')->count());
        self::assertSame(0, PaymentReconciliationFinding::query()->count());
    }

    public function test_provider_history_expiry_does_not_quarantine_a_settled_order(): void
    {
        $order = $this->pendingOrder('PKG-RECON-SETTLED-NOT-FOUND');
        app(KashierOrderSettlementService::class)->fulfillOrder(
            $order,
            'TXN-RECON-SETTLED-NOT-FOUND',
            $this->providerPayload($order, 'CAPTURED', 'TXN-RECON-SETTLED-NOT-FOUND')
        );
        Http::fake([
            'https://test-api.kashier.io/*' => Http::response([], 404),
        ]);

        $result = app(KashierReconciliationService::class)->reconcile(100);

        self::assertSame(1, $result['findings']);
        $settled = $order->fresh();
        self::assertTrue($settled->isFinanciallyEffective());
        self::assertSame('TXN-RECON-SETTLED-NOT-FOUND', $settled->transaction_id);
        self::assertSame(500, (int) $this->user->fresh()->wallet_purchased_coins);
        $this->assertDatabaseHas('payment_reconciliation_findings', [
            'order_id' => $order->id,
            'kind' => 'provider_missing_local_order',
            'state' => PaymentReconciliationFinding::STATE_OPEN,
        ]);
    }

    public function test_reconciliation_uses_payment_status_before_the_success_envelope(): void
    {
        $order = $this->pendingOrder('PKG-RECON-UNPAID');
        Http::fake([
            'https://test-api.kashier.io/*' => Http::response([
                'response' => [
                    'status' => 'SUCCESS',
                    'paymentStatus' => 'unpaid',
                    'merchantOrderId' => $order->order_ref,
                ],
            ]),
        ]);

        $result = app(KashierReconciliationService::class)->reconcile(100);

        self::assertSame(1, $result['consistent']);
        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'status' => Order::STATUS_CANCELLED,
            'financial_status' => Order::FINANCIAL_CANCELLED,
            'transaction_id' => null,
        ]);
        self::assertSame(0, (int) $this->user->fresh()->wallet_coins);
        self::assertSame(0, DB::table('wallet_transactions')->count());
    }

    #[TestWith(['CAPTURED', true])]
    #[TestWith(['DECLINED', false])]
    public function test_provider_pending_checkout_remains_open_after_local_expiry(string $providerStatus, bool $paid): void
    {
        $order = $this->pendingOrder('PKG-RECON-PROVIDER-PENDING');
        DB::table('orders')->where('id', $order->id)->update([
            'checkout_expires_at' => now()->subMinute(),
        ]);
        $order->refresh();
        Http::fake([
            'https://test-api.kashier.io/*' => Http::sequence()
                ->push($this->providerPayload($order, 'PENDING', 'TXN-PENDING'))
                ->push([], 404)
                ->push($this->providerPayload($order, $providerStatus, 'TXN-PENDING')),
        ]);

        $result = app(KashierReconciliationService::class)->reconcile(100);

        self::assertSame(1, $result['findings']);
        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'status' => Order::STATUS_PENDING,
            'financial_status' => Order::FINANCIAL_PENDING,
        ]);
        $this->assertDatabaseHas('payment_reconciliation_findings', [
            'order_id' => $order->id,
            'kind' => 'provider_pending_after_local_expiry',
            'state' => PaymentReconciliationFinding::STATE_OPEN,
        ]);
        self::assertSame(0, DB::table('wallet_transactions')->count());

        $finding = PaymentReconciliationFinding::query()->where('order_id', $order->id)->sole();
        app(KashierReconciliationService::class)->reconcile(100, true);
        self::assertSame(Order::STATUS_CANCELLED, $order->refresh()->status);
        self::assertSame(PaymentReconciliationFinding::STATE_OPEN, $finding->refresh()->state);

        app(KashierReconciliationService::class)->reconcile(100, true);
        self::assertSame($paid, $order->refresh()->isFinanciallyEffective());
        self::assertSame(PaymentReconciliationFinding::STATE_RESOLVED, $finding->refresh()->state);
    }

    /** @param 'schedule'|'notification confirmation'|'payment status'|'checkout abandon' $entry */
    #[TestWith(['schedule', 1, true])]
    #[TestWith(['notification confirmation', false, true])]
    #[TestWith(['payment status', 'pending_provider', false])]
    #[TestWith(['checkout abandon', 'pending_provider', false])]
    public function test_refund_evidence_for_another_order_leaves_this_payment_pending(
        string $entry,
        string|int|bool $expected,
        bool $showsFinding
    ): void {
        $pending = $this->pendingOrder('PKG-OTHER-REFUND-TARGET');
        $refunded = new Order(['order_ref' => 'PKG-ACTUALLY-REFUNDED']);
        Http::fake($this->providerResponse($refunded, 'REFUNDED', 'TXN-ACTUAL-REFUND'));
        $reconciliation = app(KashierReconciliationService::class);
        $checkout = app(KashierCheckoutFlowService::class);

        $observation = match ($entry) {
            'schedule' => $reconciliation->reconcile(100)['findings'],
            'notification confirmation' => $reconciliation->confirmReversal($pending),
            'payment status' => $checkout->status($pending->order_ref, true, $this->user)->getData(true)['data']['checkout_state'],
            'checkout abandon' => $checkout->abandon($pending->order_ref, $this->user)->getData(true)['data']['checkout_state'],
        };

        self::assertSame(Order::STATUS_PENDING, $pending->refresh()->status);
        self::assertSame(Order::FINANCIAL_PENDING, $pending->financial_status);
        self::assertSame(0, $pending->financialEvents()->count());
        self::assertSame($expected, $observation);

        if ($showsFinding) {
            $this->assertDatabaseHas('payment_reconciliation_findings', [
                'order_id' => $pending->id, 'provider' => 'kashier',
                'kind' => PaymentReconciliationFinding::KIND_REVERSAL_REFERENCE_MISMATCH, 'state' => PaymentReconciliationFinding::STATE_OPEN,
            ]);
        }
    }

    public function test_provider_reversal_recovers_paid_coins_idempotently(): void
    {
        $order = $this->pendingOrder('PKG-RECON-REFUND');
        Http::fake([
            'https://test-api.kashier.io/*' => Http::sequence()
                ->push($this->providerPayload($order, 'CAPTURED', 'TXN-RECON-REFUND'))
                ->push($this->providerPayload($order, 'REFUNDED', 'TXN-RECON-REFUND'))
                ->push($this->providerPayload($order, 'REFUNDED', 'TXN-RECON-REFUND')),
        ]);
        app(KashierReconciliationService::class)->reconcile(100);

        $first = app(KashierReconciliationService::class)->reconcile(100, true);
        $second = app(KashierReconciliationService::class)->reconcile(100, true);

        self::assertSame(1, $first['reversed'], json_encode($first, JSON_THROW_ON_ERROR));
        self::assertSame(1, $second['reversed'], json_encode($second, JSON_THROW_ON_ERROR));
        self::assertSame(1, $first['findings']);
        self::assertSame(1, $second['findings']);
        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'financial_status' => Order::FINANCIAL_REVIEW_REQUIRED,
            'recovered_coins' => 500,
            'unrecovered_coins' => 0,
        ]);
        self::assertSame(0, (int) $this->user->fresh()->wallet_purchased_coins);
        self::assertSame(1, DB::table('wallet_transactions')->where('category', 'package_reversal')->count());
        self::assertSame(
            1,
            DB::table('order_financial_events')
                ->where('order_id', $order->id)
                ->where('event_type', Order::FINANCIAL_REFUNDED)
                ->count()
        );
        $this->assertDatabaseHas('payment_reconciliation_findings', [
            'order_id' => $order->id,
            'kind' => 'provider_reversal_requires_review',
            'state' => PaymentReconciliationFinding::STATE_OPEN,
            'attempts' => 2,
        ]);
    }

    public function test_captured_amount_mismatch_is_quarantined_and_deduplicated(): void
    {
        $order = $this->pendingOrder('PKG-RECON-MISMATCH');
        Http::fake(['https://test-api.kashier.io/*' => Http::response([
            'response' => [
                'status' => 'CAPTURED', 'transactionId' => 'TXN-RECON-MISMATCH',
                'order_ref' => $order->order_ref, 'paymentAmount' => 149, 'currency' => 'EGP',
            ],
        ])]);

        app(KashierReconciliationService::class)->reconcile(100);
        app(KashierReconciliationService::class)->reconcile(100, true);

        $finding = PaymentReconciliationFinding::query()->firstOrFail();
        self::assertSame('captured_evidence_mismatch', $finding->kind);
        self::assertSame(149, $finding->evidence['amount']);
        self::assertSame($order->order_ref, $finding->evidence['merchant_order_id']);
        self::assertSame(PaymentReconciliationFinding::STATE_OPEN, $finding->state);
        self::assertSame(2, $finding->attempts);
        self::assertSame(Order::FINANCIAL_REVIEW_REQUIRED, $order->fresh()->financial_status);
        self::assertSame(Order::STATUS_PENDING, $order->fresh()->status);
        self::assertSame(0, (int) $this->user->fresh()->wallet_coins);
        self::assertSame(0, DB::table('wallet_transactions')->count());
    }

    public function test_provider_outage_records_operational_evidence_without_mutating_money(): void
    {
        $order = $this->pendingOrder('PKG-RECON-OFFLINE');
        Http::fake([
            'https://test-api.kashier.io/*' => Http::response([], 503),
        ]);

        $stats = app(KashierReconciliationService::class)->reconcile(100);

        self::assertSame(1, $stats['unavailable']);
        self::assertSame(1, $stats['findings']);
        $this->assertDatabaseHas('payment_reconciliation_findings', [
            'order_id' => $order->id,
            'kind' => 'provider_unavailable',
            'state' => PaymentReconciliationFinding::STATE_OPEN,
        ]);
        $this->assertDatabaseHas('payment_reconciliation_checkpoints', [
            'provider' => 'kashier',
            'last_error_code' => 'provider_unavailable',
        ]);
        self::assertSame(Order::STATUS_PENDING, $order->fresh()->status);
        self::assertSame(0, (int) $this->user->fresh()->wallet_coins);
    }

    public function test_command_fails_closed_when_the_provider_is_unavailable(): void
    {
        $this->pendingOrder('PKG-RECON-COMMAND');
        Http::fake([
            'https://test-api.kashier.io/*' => Http::response([], 503),
        ]);

        $exitCode = Artisan::call('payments:reconcile-kashier', ['--limit' => 1]);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertStringContainsString('unavailable for the entire batch', Artisan::output());
    }

    public function test_failed_reconciliation_remains_alertable_until_a_batch_succeeds(): void
    {
        $this->travelTo(now()->startOfSecond());
        $order = $this->pendingOrder('PKG-RECON-ALERT');
        $runtime = app(OperationalRuntimeService::class);
        $providerRecovered = false;
        $failureDuringRetry = null;
        Http::fake([
            'https://test-api.kashier.io/*' => function () use ($order, $runtime, &$providerRecovered, &$failureDuringRetry) {
                if (! $providerRecovered) {
                    return Http::response([], 503);
                }

                $failureDuringRetry = $runtime->snapshot()['payment_callbacks']['reconciliation_failed'];

                return Http::response($this->providerPayload($order, 'CAPTURED', 'TXN-RECON-ALERT'));
            },
        ]);

        self::assertSame(Command::FAILURE, Artisan::call('payments:reconcile-kashier', ['--limit' => 1]));
        self::assertSame(Order::STATUS_PENDING, $order->fresh()->status);
        self::assertSame(0, (int) $this->user->fresh()->wallet_coins);
        self::assertSame(1, $runtime->snapshot()['payment_callbacks']['reconciliation_failed']);
        Artisan::call('ops:monitor-runtime');
        $this->assertDatabaseHas('operational_incidents', [
            'code' => 'payment.reconciliation_failed',
            'status' => OperationalIncident::STATUS_OPEN,
        ]);

        $providerRecovered = true;
        self::assertSame(Command::SUCCESS, Artisan::call('payments:reconcile-kashier', ['--limit' => 1]));
        self::assertSame(1, $failureDuringRetry);
        self::assertSame(500, (int) $this->user->fresh()->wallet_coins);
        self::assertSame(0, $runtime->snapshot()['payment_callbacks']['reconciliation_failed']);
        Artisan::call('ops:monitor-runtime');
        $this->assertDatabaseHas('operational_incidents', [
            'code' => 'payment.reconciliation_failed',
            'status' => OperationalIncident::STATUS_RESOLVED,
        ]);
    }

    public function test_sweep_polls_orders_that_can_still_change_not_ancient_history(): void
    {
        $recentPending = $this->pendingOrder('PKG-RECON-RECENT-PENDING');
        $recentSettled = $this->settledOrder('PKG-RECON-RECENT-SETTLED', now()->subDays(30));
        $ancientSettled = $this->settledOrder('PKG-RECON-ANCIENT-SETTLED', now()->subYears(2));
        $ancientPending = $this->pendingOrder('PKG-RECON-ANCIENT-PENDING');
        DB::table('orders')->where('id', $ancientPending->id)->update(['created_at' => now()->subDays(200)]);
        Http::fake(['https://test-api.kashier.io/*' => Http::response([], 404)]);

        $stats = app(KashierReconciliationService::class)->reconcile(100);

        self::assertSame(2, $stats['checked']);
        self::assertEqualsCanonicalizing(
            [$recentPending->order_ref, $recentSettled->order_ref],
            $this->requestedReferences()
        );
        self::assertSame(Order::FINANCIAL_SETTLED, $ancientSettled->fresh()->financial_status);
        self::assertSame(Order::STATUS_PENDING, $ancientPending->fresh()->status);
    }

    public function test_pending_lane_is_newest_first_and_the_cursor_still_covers_the_window(): void
    {
        $orders = [];
        foreach (range(1, 5) as $index) {
            $orders[$index] = $this->pendingOrder('PKG-RECON-LANE-'.$index);
        }
        Http::fake(['https://test-api.kashier.io/*' => Http::response([], 404)]);

        // Limit 4: two newest pending orders, then two through the cursor.
        $first = app(KashierReconciliationService::class)->reconcile(4);

        self::assertSame(4, $first['checked']);
        self::assertSame(
            ['PKG-RECON-LANE-5', 'PKG-RECON-LANE-4', 'PKG-RECON-LANE-1', 'PKG-RECON-LANE-2'],
            $this->requestedReferences()
        );
        self::assertSame($orders[2]->id, $first['cursor']);

        $second = app(KashierReconciliationService::class)->reconcile(4);

        // Newest pending again; the cursor reaches the order neither lane had
        // seen and moves past one already inspected in this run.
        self::assertSame(
            ['PKG-RECON-LANE-5', 'PKG-RECON-LANE-4', 'PKG-RECON-LANE-3'],
            array_slice($this->requestedReferences(), 4)
        );
        self::assertSame($orders[4]->id, $second['cursor']);
        self::assertFalse($second['wrapped']);

        $third = app(KashierReconciliationService::class)->reconcile(4);
        self::assertSame($orders[5]->id, $third['cursor']);
        self::assertFalse($third['wrapped']);

        $fourth = app(KashierReconciliationService::class)->reconcile(4);
        self::assertTrue($fourth['wrapped']);
        self::assertSame($orders[2]->id, $fourth['cursor']);
        self::assertSame(1, (int) PaymentReconciliationCheckpoint::query()->value('cycles'));
    }

    /** @return list<string> */
    private function requestedReferences(): array
    {
        return Http::recorded()
            ->map(static fn (array $pair): string => rawurldecode(basename(
                (string) parse_url($pair[0]->url(), PHP_URL_PATH)
            )))
            ->values()
            ->all();
    }

    private function settledOrder(string $reference, \DateTimeInterface $createdAt): Order
    {
        $order = $this->pendingOrder($reference);
        DB::table('orders')->where('id', $order->id)->update([
            'status' => Order::STATUS_APPROVED,
            'financial_status' => Order::FINANCIAL_SETTLED,
            'transaction_id' => 'TXN-'.$reference,
            'approved_at' => $createdAt,
            'created_at' => $createdAt,
        ]);

        return $order->fresh();
    }

    private function pendingOrder(string $reference): Order
    {
        return Order::query()->create([
            'user_id' => $this->user->id,
            'package_id' => $this->package->id,
            'package_coins' => 500,
            'order_ref' => $reference,
            'payment_method' => Order::PAYMENT_METHOD_KASHIER,
            'amount' => 150,
            'discount_amount' => 0,
            'final_amount' => 150,
            'status' => Order::STATUS_PENDING,
            'financial_status' => Order::FINANCIAL_PENDING,
            'checkout_expires_at' => now()->addHour(),
        ]);
    }

    /** @return array<string, mixed> */
    private function providerResponse(
        Order $order,
        string $status,
        string $transactionId,
        int|float $amount = 150
    ): array {
        return [
            'https://test-api.kashier.io/*' => Http::response(
                $this->providerPayload($order, $status, $transactionId, $amount),
                200
            ),
        ];
    }

    /** @return array<string, mixed> */
    private function providerPayload(
        Order $order,
        string $status,
        string $transactionId,
        int|float $amount = 150
    ): array {
        return [
            'response' => [
                'status' => $status,
                'transactionId' => $transactionId,
                'merchantOrderId' => $order->order_ref,
                'amount' => $amount,
                'currency' => 'EGP',
            ],
        ];
    }
}
