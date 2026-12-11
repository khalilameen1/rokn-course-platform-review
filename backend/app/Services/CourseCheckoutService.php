<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\CourseCheckoutRejected;
use App\Models\CourseCheckout;
use App\Models\CourseEnrollment;
use App\Models\Order;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Durable consent; existing wallet/order actions remain the only debit authority. */
final readonly class CourseCheckoutService
{
    public function __construct(private CourseCheckoutQuoteService $quotes, private CourseCashOrder $orders,
        private ProductEventService $productEvents, private CourseEntitlementService $access,
        private FinancialEntitlementHoldReadService $holds) {}

    public function create(User $user, array $input): array
    {
        return DB::transaction(function () use ($user, $input): array {
            $user = User::query()->lockForUpdate()->findOrFail($user->id);
            $terms = $this->quotes->calculate($user, $input);
            $checkout = CourseCheckout::query()->create([
                'public_id' => (string) Str::uuid(), 'user_id' => $user->id,
                'course_id' => $terms['course_id'], 'channel' => $terms['channel'],
                'terms' => $terms, 'terms_hash' => $this->quotes->commercialHash($terms),
                'expires_at' => now()->addMinutes(15), 'status' => 'quoted',
            ]);
            $this->productEvents->recordCourseCheckoutTransition($user, $checkout, 'checkout_quoted');

            return $this->payload($checkout);
        }, 3);
    }

    /** GET is strictly read-only. Explicit POST resume owns any fulfillment. */
    public function show(User $user, string $id): array
    {
        return $this->payload(CourseCheckout::query()->coursePayments()->where('user_id', $user->id)->where('public_id', $id)->firstOrFail());
    }

    public function latest(User $user, int $courseId): ?array
    {
        $checkout = CourseCheckout::query()->coursePayments()->where('user_id', $user->id)->where('course_id', $courseId)
            ->where(function ($query): void {
                $query->whereIn('status', ['completed', 'reconfirm_required'])
                    ->orWhere(fn ($pending) => $pending->awaitingSettlement());
            })
            ->orderByRaw("CASE WHEN status = 'pending_payment' THEN 0 ELSE 1 END")
            ->latest('id')->first();

        if (! $checkout) {
            return null;
        }

        $payload = $this->payload($checkout);
        if ($checkout->status === 'completed' && $checkout->course_order_id) {
            // The completed checkout is a historical receipt. Only the
            // enrollment currently funded by that receipt can resume access.
            $enrollment = $user->active ? $this->access->activeEnrollmentFor((int) $user->id, $courseId) : null;
            $payload['purchase']['access_active'] = $enrollment !== null
                && $enrollment->access_plan_order_id === (int) $checkout->course_order_id
                && data_get($enrollment->access_plan_snapshot, 'code') === data_get($checkout->terms, 'access_plan_code')
                && $enrollment->order?->isFinanciallyEffective() === true
                && $enrollment->accessPlanOrder?->isFinanciallyEffective() === true
                && ! $this->holds->enrollmentHasActiveHold($enrollment, ['chat', 'plan']);
        }

        return $payload;
    }

    /**
     * The checkout a learner must settle or cancel before starting another,
     * returned beside a checkout_already_pending refusal.
     *
     * @return array{id: string, course_id: int}|null
     */
    public function awaitingSettlementSummary(User $user): ?array
    {
        $pending = CourseCheckout::query()->where('user_id', $user->id)
            ->awaitingSettlement()->latest('id')->first();

        return $pending ? ['id' => $pending->public_id, 'course_id' => (int) $pending->course_id] : null;
    }

    public function authorize(User $user, string $id): array
    {
        return DB::transaction(function () use ($user, $id): array {
            $user = User::query()->lockForUpdate()->findOrFail($user->id);
            $checkout = $this->locked($user, $id);
            if ($checkout->status !== 'quoted') {
                return $this->currentStatusLocked($user, $checkout);
            }
            if ($checkout->expires_at->isPast()) {
                return $this->stop($checkout, 'expired', 'checkout_expired');
            }
            if (! $this->stillValid($user, $checkout)) {
                return $this->stop($checkout, 'reconfirm_required', 'checkout_terms_changed');
            }
            if (CourseCheckout::query()->where('user_id', $user->id)->awaitingSettlement()
                ->where('id', '!=', $checkout->id)->exists()) {
                throw new CourseCheckoutRejected(CourseCheckoutRejected::CHECKOUT_ALREADY_PENDING);
            }
            $order = $this->orders->issue($checkout);
            $checkout->update(['status' => 'pending_payment', 'authorized_at' => now(), 'course_order_id' => $order->id]);
            $this->productEvents->recordCourseCheckoutTransition($user, $checkout, 'purchase_started');

            return $this->payload($checkout);
        }, 3);
    }

    public function resume(User $user, string $id): array
    {
        return DB::transaction(function () use ($user, $id): array {
            $user = User::query()->lockForUpdate()->findOrFail($user->id);

            return $this->currentStatusLocked($user, $this->locked($user, $id));
        }, 3);
    }

    public function cancel(User $user, string $id): array
    {
        return DB::transaction(function () use ($user, $id): array {
            User::query()->lockForUpdate()->findOrFail($user->id);
            $checkout = $this->locked($user, $id);
            if ($checkout->course_order_id && $checkout->status === 'pending_payment') {
                return $this->currentStatusLocked($user, $checkout);
            }
            if (in_array($checkout->status, ['quoted', 'pending_payment'], true)
                || ($checkout->status === 'expired' && $checkout->error_code === 'checkout_expired')) {
                return $this->stop($checkout, 'cancelled', 'checkout_cancelled');
            }

            return $this->payload($checkout);
        }, 3);
    }

    private function currentStatusLocked(User $user, CourseCheckout $checkout): array
    {
        if (! $user->active) {
            return $this->stop($checkout, 'reconfirm_required', 'account_inactive');
        }
        if ($checkout->status === 'completed') {
            $order = Order::query()->find($checkout->course_order_id);
            if (! $order || ! $order->isFinanciallyEffective()) {
                return $this->stop($checkout, 'reconfirm_required', 'course_access_under_review');
            }

            return $this->payload($checkout);
        }
        if (! in_array($checkout->status, ['quoted', 'pending_payment'], true)) {
            return $this->payload($checkout);
        }
        if ($checkout->quoteHasExpired()) {
            return $this->stop($checkout, 'expired', 'checkout_expired');
        }
        if ($checkout->status !== 'pending_payment') {
            return $this->payload($checkout);
        }
        if ($checkout->course_order_id) {
            $order = Order::findOrFail($checkout->course_order_id);
            if (in_array($order->status, [Order::STATUS_CANCELLED, Order::STATUS_REJECTED], true)) {
                return $this->stop($checkout, 'cancelled', 'checkout_cancelled');
            }

            return $this->payload($checkout);
        }
        return $this->stop($checkout, 'reconfirm_required', 'checkout_terms_changed');
    }

    private function stillValid(User $user, CourseCheckout $checkout): bool
    {
        try {
            $fresh = $this->quotes->calculate($user, $checkout->terms);
            return hash_equals($checkout->terms_hash, $this->quotes->commercialHash($fresh));
        } catch (\DomainException|ValidationException|ModelNotFoundException) {
            return false;
        }
    }

    private function locked(User $user, string $id): CourseCheckout
    {
        return CourseCheckout::query()->coursePayments()->where('user_id', $user->id)->where('public_id', $id)->lockForUpdate()->firstOrFail();
    }

    private function stop(CourseCheckout $checkout, string $status, string $code): array
    {
        $checkout->forceFill(['status' => $status, 'error_code' => $code])->save();

        return $this->payload($checkout);
    }

    private function payload(CourseCheckout $checkout): array
    {
        $terms = $checkout->terms;
        unset($terms['plan_contract'], $terms['enrollment_order_id'], $terms['selected_package'], $terms['recommended_packages']);
        $order = $checkout->course_order_id ? Order::find($checkout->course_order_id) : null;
        $checkoutUrl = $order && $checkout->status === 'pending_payment'
            ? app(CourseBrowserPaymentService::class)->urlFor($order, $checkout->public_id)
            : null;

        return array_merge($terms, ['id' => $checkout->public_id, 'status' => $checkout->status,
            'payment' => $order ? [
                'order_ref' => $order->order_ref,
                ...($checkoutUrl !== null ? ['checkout_url' => $checkoutUrl] : []),
                'can_resume' => $checkoutUrl !== null,
                'expires_at' => $order->checkout_expires_at?->toIso8601String(),
            ] : null,
            'expires_at' => $checkout->expires_at->toIso8601String(), 'error_code' => $checkout->error_code,
            'purchase' => $checkout->status === 'completed' && $checkout->course_order_id ? ['order_id' => (int) $checkout->course_order_id,
                'enrollment_id' => CourseEnrollment::query()->where('user_id', $checkout->user_id)->where('course_id', $checkout->course_id)->value('id')] : null]);
    }
}
