<?php

declare(strict_types=1);

namespace App\Http\Controllers\API;

use App\Models\CourseAccessPlan;
use App\Exceptions\CourseCheckoutRejected;
use App\Http\Controllers\Controller;
use App\Models\CourseCheckout;
use App\Models\User;
use App\Services\ApiResponseService;
use App\Services\CourseCheckoutService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** HTTP adapter for the isolated, tested checkout service. GET never fulfills. */
final class CourseCheckoutController extends Controller
{
    public function __construct(
        private readonly CourseCheckoutService $checkouts,
        private readonly ApiResponseService $responses
    ) {}

    public function create(Request $request): JsonResponse
    {
        if ($request->filled('coupon_code')) {
            return $this->responses->error(
                'كوبونات الخصم غير متاحة لدفع الكورس', 409,
                additional: ['code' => CourseCheckoutRejected::COUPON_NOT_APPLICABLE],
            );
        }
        $input = $request->validate([
            'course_id' => ['required', 'integer', 'exists:courses,id'],
            'access_plan_code' => ['required', Rule::in(CourseAccessPlan::codes())],
            'mode' => ['sometimes', Rule::in(['purchase', 'upgrade'])],
            'required_feature' => ['sometimes', Rule::in(CourseCheckout::REQUIRED_FEATURES)],
            'channel' => ['required', Rule::in(['direct'])],
            'funding_mode' => ['sometimes', Rule::in(['course_payment'])],
        ]);

        $input['funding_mode'] = 'course_payment';

        return $this->respond(fn (User $user) => $this->checkouts->create($user, $input));
    }

    public function latest(Request $request): JsonResponse
    {
        $input = $request->validate(['course_id' => ['required', 'integer', 'min:1']]);

        return $this->respond(fn (User $user) => $this->checkouts->latest($user, (int) $input['course_id']));
    }

    public function show(string $checkout): JsonResponse
    {
        return $this->respond(fn (User $user) => $this->checkouts->show($user, $checkout));
    }

    public function resume(string $checkout): JsonResponse
    {
        return $this->respond(fn (User $user) => $this->checkedPayment($user, $checkout, false));
    }

    public function authorizeCheckout(string $checkout): JsonResponse
    {
        return $this->respond(fn (User $user) => $this->checkouts->authorize($user, $checkout));
    }

    public function cancel(string $checkout): JsonResponse
    {
        return $this->respond(fn (User $user) => $this->checkedPayment($user, $checkout, true));
    }

    private function checkedPayment(User $user, string $id, bool $abandon): array
    {
        $attempt = CourseCheckout::where('user_id', $user->id)->where('public_id', $id)->firstOrFail();
        $provider = null;
        if ($attempt->status === 'pending_payment' && $attempt->course_order_id) {
            $order = \App\Models\Order::where('user_id', $user->id)->where('course_id', $attempt->course_id)
                ->where('payment_method', \App\Models\Order::PAYMENT_METHOD_KASHIER)->findOrFail($attempt->course_order_id);
            $payments = app(\App\Services\KashierCheckoutFlowService::class);
            $response = $abandon ? $payments->abandon($order->order_ref, $user) : $payments->status($order->order_ref, true, $user);
            $provider = $response->getData(true)['data'];
        }
        $result = $abandon ? $this->checkouts->cancel($user, $id) : $this->checkouts->resume($user, $id);
        if ($result['status'] === 'pending_payment' && ($provider['checkout_state'] ?? null) === 'pending_provider'
            && ($result['payment']['order_ref'] ?? null) === $provider['order_ref']) {
            $result['payment']['can_resume'] = false;
            unset($result['payment']['checkout_url']);
        }

        return $result;
    }

    /** @param callable(User): ?array<string, mixed> $operation */
    private function respond(callable $operation): JsonResponse
    {
        /** @var User $user */
        $user = auth('api')->user();
        try {
            return $this->responses->success($operation($user), 'تم تحديث الاشتراك');
        } catch (\DomainException $exception) {
            $code = CourseCheckoutRejected::codeFor($exception);
            if ($code === CourseCheckoutRejected::CHECKOUT_ALREADY_PENDING) {
                return $this->responses->error(
                    "عندك محاولة دفع لم تُحسم\nارجع إليها أو ألغها قبل بدء محاولة جديدة",
                    409,
                    ['active_checkout' => $this->checkouts->awaitingSettlementSummary($user)],
                    ['code' => $code]
                );
            }

            return $this->responses->error('راجع تفاصيل الاشتراك قبل المتابعة', 409, additional: ['code' => $code]);
        }
    }
}
