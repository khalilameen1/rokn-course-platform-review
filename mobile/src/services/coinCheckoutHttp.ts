import {defer, firstValueFrom, retry, timer} from 'rxjs';
import {retryAfterMs} from './networkExperience';
import {publicRequest} from '../constants/api';
import {
  assertAccountSessionBoundary,
  type AccountSessionBoundary,
} from './accountStorage';
import {
  asRecord,
  errorCode,
  errorPayload,
  errorStatus,
} from '../utils/errorPayload';
import type {CoinCheckoutOrderStatus} from './coinCheckoutTypes';
import {isCoursePaymentUrl} from './coursePaymentUrl';

type CheckoutInitiation =
  | {
      state: 'payable';
      paymentUrl: string;
      orderRef: string;
      idempotencyKey: string;
    }
  | {
      state: 'paid';
      orderRef: string;
      coinsAdded: number;
    };

export type CheckoutFailure = {
  code: string;
  orderRef: string;
  status: string;
  paymentUrl: string;
  amount?: number;
  packageId?: number;
  packageCoins?: number;
};

const ORDER_REFERENCE_PATTERN = /^[a-zA-Z0-9_-]{8,100}$/;

const responseData = (response: unknown, contractError: string) => {
  const responseRecord = asRecord(response);
  const envelope = asRecord(responseRecord?.data);
  const data = asRecord(envelope?.data);
  if (!data) throw new Error(contractError);
  return data;
};

const finitePositiveNumber = (value: unknown) => {
  const number = Number(value);
  return Number.isFinite(number) && number > 0 ? number : undefined;
};

const isClosedWithoutCredit = (status: string, financialStatus: string) =>
  ['failed', 'cancelled', 'rejected'].includes(status) ||
  (status === 'approved' &&
    ['refunded', 'chargeback', 'reversed', 'partially_recovered'].includes(financialStatus));

const positiveInteger = (value: unknown) => {
  const number = Number(value);
  return Number.isSafeInteger(number) && number > 0 ? number : undefined;
};

export const parseCoinCheckoutFailure = (error: unknown): CheckoutFailure => {
  const envelope = errorPayload(error);
  const data = asRecord(envelope.data);
  const packageData = asRecord(data?.package);
  return {
    code: errorCode(error),
    orderRef: String(data?.order_ref || '').trim(),
    status: String(data?.status || '').toLowerCase(),
    paymentUrl: String(data?.payment_url || '').trim(),
    amount: finitePositiveNumber(data?.amount),
    packageId: positiveInteger(packageData?.id),
    packageCoins: positiveInteger(packageData?.coins),
  };
};

export const initiateCoinCheckout = async (
  request: {
    packageId: number;
    expectedAmount: number;
    expectedCoins: number;
    idempotencyKey: string;
    courseCheckoutId?: string;
    browser?: boolean;
  },
  boundary: AccountSessionBoundary,
): Promise<CheckoutInitiation> => {
  assertAccountSessionBoundary(boundary);
  const response = await publicRequest.post(
    'payment/initiate',
    {
      package_id: request.packageId,
      expected_amount: request.expectedAmount,
      expected_coins: request.expectedCoins,
      idempotency_key: request.idempotencyKey,
      ...(request.browser ? {checkout_surface: 'browser'} : {}),
      ...(request.courseCheckoutId
        ? {course_checkout_id: request.courseCheckoutId}
        : {}),
    },
    {headers: {'Idempotency-Key': request.idempotencyKey}},
  );
  assertAccountSessionBoundary(boundary);
  const data = responseData(response, 'PAYMENT_SESSION_CONTRACT_INVALID');
  const orderRef = String(data.order_ref || '').trim();
  if (data.checkout_state === 'paid') {
    if (
      data.order_status !== 'approved' ||
      data.financial_status !== 'settled' ||
      !ORDER_REFERENCE_PATTERN.test(orderRef) ||
      typeof data.coins_added !== 'number' ||
      !Number.isSafeInteger(data.coins_added) ||
      data.coins_added <= 0
    ) {
      throw new Error('PAYMENT_SESSION_CONTRACT_INVALID');
    }
    return {state: 'paid', orderRef, coinsAdded: data.coins_added};
  }
  const paymentUrl = String(data.payment_url || '').trim();
  const idempotencyKey = String(data.idempotency_key || '').toLowerCase();
  if (
    !(request.browser
      ? isCoursePaymentUrl(paymentUrl)
      : /^https:\/\/checkout\.kashier\.io(?:\/|\?|$)/i.test(paymentUrl)) ||
    (request.browser &&
      (!request.courseCheckoutId ||
        data.course_checkout_id !== request.courseCheckoutId ||
        !new URL(paymentUrl).pathname.endsWith(
          `/course-payment/${request.courseCheckoutId}`,
        ))) ||
    !ORDER_REFERENCE_PATTERN.test(orderRef) ||
    idempotencyKey !== request.idempotencyKey
  ) {
    throw new Error('PAYMENT_SESSION_CONTRACT_INVALID');
  }
  return {state: 'payable', paymentUrl, orderRef, idempotencyKey};
};

export const reconcileCoinCheckoutOrder = async (
  orderRef: string,
  boundary: AccountSessionBoundary,
  attempts = 4,
): Promise<CoinCheckoutOrderStatus> => {
  const normalizedOrderRef = String(orderRef).trim();
  if (!ORDER_REFERENCE_PATTERN.test(normalizedOrderRef)) {
    throw new Error('PAYMENT_ORDER_REFERENCE_INVALID');
  }

  const pending: CoinCheckoutOrderStatus = {
    approved: false,
    pending: true,
    coinsAdded: 0,
  };
  if (attempts <= 0) return pending;
  const retryPending = new Error('PAYMENT_CONFIRMATION_PENDING');
  const readOrder = async (): Promise<CoinCheckoutOrderStatus> => {
    assertAccountSessionBoundary(boundary);
    let response: unknown;
    try {
      response = await publicRequest.post(
        `payment/reconcile/${encodeURIComponent(normalizedOrderRef)}`,
      );
      assertAccountSessionBoundary(boundary);
    } catch (error: unknown) {
      assertAccountSessionBoundary(boundary);
      const status = errorStatus(error);
      const code = errorCode(error);
      if (status === 404 || code === 'order_not_found') {
        return {approved: false, pending: false, coinsAdded: 0};
      }
      if (
        status >= 400 &&
        status < 500 &&
        ![408, 409, 425, 429].includes(status)
      ) {
        throw error;
      }
      // Resume on the next recovery pass instead of polling inside the provider cooldown.
      if ((retryAfterMs(error) ?? 0) > 0) return pending;
      throw retryPending;
    }

    const data = responseData(response, 'PAYMENT_STATUS_CONTRACT_INVALID');
    const status = String(data.status || '').toLowerCase();
    const financialStatus = String(data.financial_status || '').toLowerCase();
    const packageData = asRecord(data.package);
    if (status === 'approved' && financialStatus === 'settled') {
      const coinsAdded = positiveInteger(packageData?.coins);
      if (!coinsAdded) throw new Error('PAYMENT_STATUS_CONTRACT_INVALID');
      return {approved: true, pending: false, coinsAdded};
    }
    if (status === 'approved' && financialStatus === 'review_required') {
      return {approved: false, pending: true, coinsAdded: 0};
    }
    if (isClosedWithoutCredit(status, financialStatus)) {
      return {approved: false, pending: false, coinsAdded: 0};
    }
    if (!status || !financialStatus) {
      throw new Error('PAYMENT_STATUS_CONTRACT_INVALID');
    }
    throw retryPending;
  };

  try {
    return await firstValueFrom(
      defer(readOrder).pipe(
        retry({
          count: Math.max(0, Math.ceil(attempts) - 1),
          delay: (error, retryCount) => {
            if (error !== retryPending) throw error;
            return timer(900 + (retryCount - 1) * 350);
          },
        }),
      ),
    );
  } catch (error) {
    if (error === retryPending) return pending;
    throw error;
  }
};

export const abandonCoinCheckoutOrder = async (
  orderRef: string,
  boundary: AccountSessionBoundary,
): Promise<CoinCheckoutOrderStatus> => {
  assertAccountSessionBoundary(boundary);
  try {
    const response = await publicRequest.post(
      `payment/abandon/${encodeURIComponent(orderRef)}`,
    );
    assertAccountSessionBoundary(boundary);
    const data = responseData(response, 'PAYMENT_ABANDON_CONTRACT_INVALID');
    const status = String(data.status || '').toLowerCase();
    const financialStatus = String(data.financial_status || '').toLowerCase();
    const coinsAdded = positiveInteger(data.coins_added) ?? 0;
    const approved = status === 'approved' && financialStatus === 'settled';
    const terminal = isClosedWithoutCredit(status, financialStatus);
    return {
      approved,
      pending: !approved && !terminal,
      coinsAdded,
    };
  } catch (error: unknown) {
    assertAccountSessionBoundary(boundary);
    const status = errorStatus(error);
    const code = errorCode(error);
    if (status === 404 || code === 'order_not_found') {
      return {approved: false, pending: false, coinsAdded: 0};
    }
    if (
      status >= 400 &&
      status < 500 &&
      ![408, 409, 425, 429].includes(status)
    ) {
      throw error;
    }
    return {approved: false, pending: true, coinsAdded: 0};
  }
};
