import {assertAccountSessionBoundary, captureAccountSessionBoundary} from './accountStorage';
import {coinCheckoutOwnerKey} from './coinCheckoutAttemptStore';
import {emitCoinCheckoutCreditOnce, runCoinCheckoutReconciliationSingleFlight} from './coinCheckoutCoordinator';
import {reconcilePendingCoinCheckoutAttempts} from './coinCheckoutRecovery';
import {canRecoverExternalCheckout} from './checkoutRouting';

export const reconcilePendingCoinCheckout = async () => {
  if (!canRecoverExternalCheckout) return null;
  const boundary = await captureAccountSessionBoundary();
  const ownerKey = `${await coinCheckoutOwnerKey(boundary)}:${boundary.epoch}`;
  return runCoinCheckoutReconciliationSingleFlight(ownerKey, async () => {
    const result = await reconcilePendingCoinCheckoutAttempts(boundary);
    assertAccountSessionBoundary(boundary);
    if (result?.credits.length) {
      emitCoinCheckoutCreditOnce(boundary, ...result.credits);
    }
    return result;
  });
};
