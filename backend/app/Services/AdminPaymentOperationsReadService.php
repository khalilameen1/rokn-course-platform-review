<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Order;
use App\Models\PaymentReconciliationFinding;
use App\Models\User;
use App\Support\BusinessClock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

final readonly class AdminPaymentOperationsReadService
{
    public const SEARCH_LENGTH = 1000;

    public const PARTY_SEARCH_LENGTH = 120;

    public const MAX_FILTER_AMOUNT = 9999999999.99;

    public function __construct(
        private PaymentChannelReportService $channels,
        private CourseFinancialLedgerReportService $financialLedger,
        private PaymentOperationState $states
    ) {}

    /** @param array<string, mixed> $filters @return array<string, mixed> */
    public function index(array $filters): array
    {
        $query = $this->filteredOrders($filters);
        $filteredScope = clone $query;

        $orders = $query
            ->latest('created_at')
            ->latest('id')
            ->paginate(25)
            ->withQueryString();
        $this->decorate($orders->getCollection());

        return ['orders' => $orders, 'filters' => $filters] + $this->summary($filteredScope);
    }

    /** Financial summaries use the same filtered scope without loading a page of orders. */
    public function report(array $filters): array
    {
        return $this->summary($this->filteredOrders($filters));
    }

    private function summary(Builder $filteredScope): array
    {
        // Totals supply aggregate columns even when the filtered table selects orders.*.
        $filteredScope->select([]);
        $paymentChannelReport = $this->channels->summary(null, null, clone $filteredScope);
        $rawStatusCounts = (clone $filteredScope)
            ->withoutEagerLoads()
            ->reorder()
            ->selectRaw('status, COUNT(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');
        $paymentMethodOptions = collect($this->channelLabels());

        return [
            'stats' => [
                'total' => (int) $rawStatusCounts->sum(),
                'pending' => (int) ($rawStatusCounts[Order::STATUS_PENDING] ?? 0),
                'approved' => (int) ($rawStatusCounts[Order::STATUS_APPROVED] ?? 0),
                'rejected' => (int) ($rawStatusCounts[Order::STATUS_REJECTED] ?? 0),
                'cancelled' => (int) ($rawStatusCounts[Order::STATUS_CANCELLED] ?? 0),
                'total_amount' => $paymentChannelReport['egp']['confirmed_gross_amount'],
                'catalog_estimated_amount' => $paymentChannelReport['egp']['catalog_estimated_gross_amount'],
            ],
            'paymentMethodOptions' => $paymentMethodOptions,
            'paymentMethodLabels' => $paymentMethodOptions->all(),
            'paymentChannelReport' => $paymentChannelReport,
        ];
    }

    /**
     * Stream the filtered orders in id order using the list's own filters
     * and state labels, chunk by chunk, so an export never loads the whole
     * table (same streamed pattern as the support-case and course-code CSVs).
     *
     * @param  array<string, mixed>  $filters
     * @param  callable(Order):void  $each
     * @return bool Whether matching records remain after the export limit.
     */
    public function eachForExport(array $filters, callable $each, int $limit = 50000): bool
    {
        $query = $this->filteredOrders($filters);
        $seen = 0;
        return ! $query->reorder()->limit($limit + 1)->chunkById(500, function (Collection $orders) use ($each, $limit, &$seen): bool {
            $this->decorate($orders);
            foreach ($orders as $order) {
                if ($seen++ >= $limit) {
                    return false;
                }
                $each($order);
            }

            return true;
        }, 'orders.id', 'id');
    }

    /** @return array<string, mixed> */
    public function show(Order $order): array
    {
        $order->load([
            'user', 'course', 'package', 'coupon', 'courseCode', 'approvedBy',
            'storePurchase', 'latestPaymentReconciliationFinding', 'courseFundingCheckout',
        ]);
        $this->decorate(collect([$order]));

        return [
            'order' => $order,
            'paymentMethodLabels' => $this->channelLabels(),
            'reconciliationFindingsCount' => PaymentReconciliationFinding::query()
                ->where('order_ref', $order->order_ref)
                ->count(),
        ];
    }

    /** Provider checkout attempts that still need operational follow-up. */
    public function openProviderCheckouts(): Builder
    {
        return $this->states->openProviderCheckouts();
    }

    /** @return array<string, string> */
    public function channelLabels(): array
    {
        return $this->channels->labels() + [
            Order::PAYMENT_METHOD_WALLET_COINS => 'عملات ركن',
            Order::PAYMENT_METHOD_COURSE_CODE => 'كود جهة تعليمية',
        ];
    }

    /** @param Collection<int, Order> $orders */
    public function decorate(Collection $orders): void
    {
        $this->financialLedger->attachAllocations($orders);
        foreach ($orders as $order) {
            $providerStatus = $this->states->providerStatus($order);
            $state = $this->states->classify($order, $providerStatus);

            $order->setAttribute('payment_operation_state', $state);
            $order->setAttribute('payment_operation_label', self::stateLabels()[$state]);
            $order->setAttribute('payment_operation_tone', self::stateTones()[$state]);
            $order->setAttribute('provider_evidence_status', $providerStatus);
            $order->setAttribute('provider_evidence_source', $this->evidenceSource($order));
        }
    }

    /** @return Builder<Order> */
    public function ordersQuery(): Builder
    {
        return Order::query()->with([
            'user', 'course', 'package', 'coupon', 'courseCode', 'approvedBy',
            'storePurchase', 'latestPaymentReconciliationFinding',
        ]);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<Order>
     */
    private function filteredOrders(array $filters): Builder
    {
        $query = $this->ordersQuery();
        $this->applyStudentFilter($query, $filters);
        $this->applyFilters($query, $filters);

        return $query;
    }

    /** @param array<string, mixed> $filters */
    public function applyStudentFilter(Builder $query, array $filters): void
    {
        if (empty($filters['user_search'])) {
            return;
        }

        $search = trim((string) $filters['user_search']);
        $escaped = '%'.addcslashes($search, '%_\\').'%';
        // Finance searches include soft-deleted users, like Order::user().
        // Materialize matching IDs once instead of visiting users for every order.
        $matchingStudents = User::withTrashed()->select('users.id as matching_user_id')
            ->distinct()
            ->where(static function (Builder $match) use ($escaped): void {
                $match->where('name', 'like', $escaped)
                    ->orWhere('name_ar', 'like', $escaped)
                    ->orWhere('name_en', 'like', $escaped)
                    ->orWhere('email', 'like', $escaped)
                    ->orWhere('phone', 'like', $escaped);
            });
        $query->select('orders.*')->joinSub(
            $matchingStudents,
            'matching_students',
            'matching_students.matching_user_id',
            '=',
            'orders.user_id',
        );
    }

    /** @param array<string, mixed> $filters */
    public function applyFilters(Builder $query, array $filters): void
    {
        if (! empty($filters['search'])) {
            $this->applySearch($query, (string) $filters['search']);
        }
        if (! empty($filters['state'])) {
            $this->states->applyFilter($query, (string) $filters['state']);
        }
        if (! empty($filters['payment_method'])) {
            $query->where('payment_method', $filters['payment_method']);
        }
        if (! empty($filters['package_id'])) {
            $query->where('package_id', (int) $filters['package_id']);
        }
        if (! empty($filters['course_search'])) {
            $search = '%'.addcslashes(trim((string) $filters['course_search']), '%_\\').'%';
            $query->whereHas('course', static function (Builder $course) use ($search): void {
                $course->where(function (Builder $match) use ($search): void {
                    $match->where('name_ar', 'like', $search)
                        ->orWhere('name_en', 'like', $search);
                });
            });
        }
        if (! empty($filters['date_from'])) {
            [$from] = BusinessClock::localDayRangeUtc((string) $filters['date_from']);
            $query->where('orders.created_at', '>=', $from);
        }
        if (! empty($filters['date_to'])) {
            [, $toExclusive] = BusinessClock::localDayRangeUtc((string) $filters['date_to']);
            $query->where('orders.created_at', '<', $toExclusive);
        }
        if (isset($filters['amount_min'])) {
            $query->where('final_amount', '>=', (float) $filters['amount_min']);
        }
        if (isset($filters['amount_max'])) {
            $query->where('final_amount', '<=', (float) $filters['amount_max']);
        }
    }

    /** One search contract for the native table and its streamed export. */
    public function applySearch(Builder $query, string $search): void
    {
        $search = trim($search);
        if ($search === '') {
            return;
        }
        $pattern = '%'.addcslashes($search, '%_\\').'%';
        $query->where(function (Builder $match) use ($search, $pattern): void {
            $match->where('order_ref', 'like', $pattern);
            if (ctype_digit($search)) {
                $match->orWhere('orders.id', $search);
            }
            $match->orWhereHas('user', fn (Builder $user) => $user->where(function (Builder $person) use ($pattern): void {
                $person->where('name', 'like', $pattern)->orWhere('name_ar', 'like', $pattern)
                    ->orWhere('name_en', 'like', $pattern)->orWhere('email', 'like', $pattern)->orWhere('phone', 'like', $pattern);
            }));
        });
    }

    private function evidenceSource(Order $order): ?string
    {
        if ($order->storePurchase) {
            return $order->storePurchase->provider;
        }
        $source = data_get($order->payment_gateway_response, 'verified_via')
            ?? data_get($order->payment_gateway_response, 'source');
        $source = trim((string) $source);

        if ($source === '' && $order->latestPaymentReconciliationFinding) {
            $source = (string) $order->latestPaymentReconciliationFinding->provider;
        }

        return $source !== '' ? $source : null;
    }

    /** @return array<string, string> */
    public static function stateLabels(): array
    {
        return [
            'created' => 'بدأت المحاولة',
            'pending' => 'قيد التأكيد',
            'paid' => 'مدفوع',
            'failed' => 'فشل الدفع',
            'expired' => 'انتهت المحاولة',
            'cancelled' => 'أُغلقت العملية',
        ];
    }

    /** @return array<string, string> */
    public static function stateTones(): array
    {
        return [
            'created' => 'info',
            'pending' => 'warning',
            'paid' => 'success',
            'failed' => 'danger',
            'expired' => 'muted',
            'cancelled' => 'muted',
        ];
    }
}
