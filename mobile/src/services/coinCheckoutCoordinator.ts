import {LRUCache} from 'lru-cache';
import type {AccountSessionBoundary} from './accountStorage';
import type {
  CoinCheckoutRecoveryBatch,
  CoinCheckoutResult,
} from './coinCheckoutTypes';
import {notifyWalletSettlement} from './walletSettlement';

const reconciliationFlights = new Map<
  string,
  Promise<CoinCheckoutRecoveryBatch | null>
>();
const MAX_EMITTED_CREDITS = 128;
const emittedCredits = new LRUCache<string, true>({max: MAX_EMITTED_CREDITS});

export const runCoinCheckoutReconciliationSingleFlight = (
  ownerKey: string,
  operation: () => Promise<CoinCheckoutRecoveryBatch | null>,
) => {
  const current = reconciliationFlights.get(ownerKey);
  if (current) return current;
  const flight = operation().finally(() => {
    if (reconciliationFlights.get(ownerKey) === flight) {
      reconciliationFlights.delete(ownerKey);
    }
  });
  reconciliationFlights.set(ownerKey, flight);
  return flight;
};

/** Remember each verified order once and refresh the account once per batch. */
export const emitCoinCheckoutCreditOnce = (
  boundary: AccountSessionBoundary,
  ...results: CoinCheckoutResult[]
) => {
  let addedCredit = false;
  for (const result of results) {
    if (!result.success || !result.orderRef) continue;
    const creditKey = `${boundary.scope}:${result.orderRef}`;
    if (emittedCredits.has(creditKey)) continue;
    emittedCredits.set(creditKey, true);
    addedCredit = true;
  }
  if (!addedCredit) return;
  try {
    notifyWalletSettlement(boundary);
  } catch {
    // The account changed after settlement. Its balance is no longer shown.
  }
};
