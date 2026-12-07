import {
  assertAccountSessionBoundary,
  type AccountSessionBoundary,
} from './accountStorage';
import {
  clearCoinCheckoutAttempt,
  readCoinCheckoutAttempts,
} from './coinCheckoutAttemptStore';
import {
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
    // A local intent without an order never reached a payable state.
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
