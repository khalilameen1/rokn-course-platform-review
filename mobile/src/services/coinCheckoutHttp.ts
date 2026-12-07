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
  errorStatus,
} from '../utils/errorPayload';
import type {CoinCheckoutOrderStatus} from './coinCheckoutTypes';

const ORDER_REFERENCE_PATTERN = /^[a-zA-Z0-9_-]{8,100}$/;

const responseData = (response: unknown, contractError: string) => {
  const responseRecord = asRecord(response);
  const envelope = asRecord(responseRecord?.data);
  const data = asRecord(envelope?.data);
  if (!data) throw new Error(contractError);
  return data;
};

const positiveInteger = (value: unknown) => {
  const number = Number(value);
  return Number.isSafeInteger(number) && number > 0 ? number : undefined;
};

const isClosedWithoutCredit = (status: string, financialStatus: string) =>
  ['failed', 'cancelled', 'rejected'].includes(status) ||
  (status === 'approved' &&
    ['refunded', 'chargeback', 'reversed', 'partially_recovered'].includes(financialStatus));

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
