import {
  assertAccountSessionBoundary,
  type AccountSessionBoundary,
} from './accountStorage';
import {
  clearCoinCheckoutAttempt,
  readCoinCheckoutAttempts,
} from './coinCheckoutAttemptStore';
import {
  abandonCoinCheckoutOrder,
  reconcileCoinCheckoutOrder,
} from './coinCheckoutHttp';
import {
  isTransientAvailabilityFailure,
  networkFailureKind,
} from './networkExperience';
import {reportClientError} from './operationalTelemetry';
import type {
  CoinCheckoutAttempt,
  CoinCheckoutRecoveryBatch,
  CoinCheckoutResult,
} from './coinCheckoutTypes';

export const reconcileCoinCheckoutAttempt = async (
  attempt: CoinCheckoutAttempt,
  boundary: AccountSessionBoundary,
): Promise<CoinCheckoutResult> => {
  assertAccountSessionBoundary(boundary);
  if (!attempt.orderRef) {
    // Recovery may reconcile an order which the learner actually opened, but
    // it must never create one from a client-only intent. Doing so on launch,
    // foreground or package switch manufactures a `pending` payment which the
    // learner never saw. If initiation previously reached the server but its
    // response was lost, the next explicit tap is still recovered by the
    // server's `pending_checkout_exists` contract.
    await clearCoinCheckoutAttempt(attempt.idempotencyKey, boundary);
    return {
      success: false,
      pending: false,
      cancelled: true,
      coinsAdded: 0,
    };
  }

  const status = await reconcileCoinCheckoutOrder(
    attempt.orderRef,
    boundary,
    1,
  );
  if (!status.pending) {
    await clearCoinCheckoutAttempt(attempt.idempotencyKey, boundary);
  }
  return {
    success: status.approved,
    pending: status.pending,
    cancelled: false,
    coinsAdded: status.approved ? status.coinsAdded : 0,
    orderRef: attempt.orderRef,
  };
};

export const reconcilePendingCoinCheckoutAttempts = async (
  boundary: AccountSessionBoundary,
): Promise<CoinCheckoutRecoveryBatch | null> => {
  assertAccountSessionBoundary(boundary);
  const attempts = await readCoinCheckoutAttempts(boundary);
  if (attempts.length === 0) return null;

  const credits: CoinCheckoutResult[] = [];
  let pending = false;
  for (const attempt of attempts) {
    assertAccountSessionBoundary(boundary);
    try {
      const result = await reconcileCoinCheckoutAttempt(attempt, boundary);
      if (result.success) credits.push(result);
      pending ||= result.pending;
    } catch (error: unknown) {
      // A damaged or temporarily unavailable older order must not hide a
      // settled sibling. Account changes still escape through this assertion.
      assertAccountSessionBoundary(boundary);
      pending ||= isTransientAvailabilityFailure(error);
      const failure = networkFailureKind(error);
      if (failure !== 'cancelled' && failure !== 'offline') {
        void reportClientError(
          error instanceof Error ? error : new Error('payment_recovery_failed'),
          {
            source: 'coin_checkout_recovery',
            endpoint: 'payment/reconcile',
            orderRef: attempt.orderRef,
          },
        );
      }
    }
  }

  return {credits, pending};
};

export const retireCoinCheckoutAttempt = async (
  attempt: CoinCheckoutAttempt,
  boundary: AccountSessionBoundary,
): Promise<CoinCheckoutResult> => {
  let orderRef = attempt.orderRef;
  if (!orderRef) {
    const recovered = await reconcileCoinCheckoutAttempt(attempt, boundary);
    if (recovered.success || !recovered.pending || !recovered.orderRef) {
      return recovered;
    }
    orderRef = recovered.orderRef;
  }

  return retireCoinCheckoutOrder(orderRef, boundary, attempt.idempotencyKey);
};

export const retireCoinCheckoutOrder = async (
  orderRef: string,
  boundary: AccountSessionBoundary,
  savedAttemptKey?: string,
): Promise<CoinCheckoutResult> => {
  const abandoned = await abandonCoinCheckoutOrder(orderRef, boundary);
  if (!abandoned.pending && savedAttemptKey) {
    await clearCoinCheckoutAttempt(savedAttemptKey, boundary);
  }
  return {
    success: abandoned.approved,
    pending: abandoned.pending,
    cancelled: !abandoned.approved && !abandoned.pending,
    coinsAdded: abandoned.approved ? abandoned.coinsAdded : 0,
    orderRef,
  };
};

export const reconcileCoinCheckoutPackageSwitch = async (
  selectedPackageId: number,
  boundary: AccountSessionBoundary,
): Promise<CoinCheckoutResult | null> => {
  const attempts = await readCoinCheckoutAttempts(boundary);
  for (const attempt of attempts) {
    if (attempt.packageId === selectedPackageId) continue;
    assertAccountSessionBoundary(boundary);
    const retired = await retireCoinCheckoutAttempt(attempt, boundary);
    if (retired.success || retired.pending) return retired;
  }
  return null;
};
