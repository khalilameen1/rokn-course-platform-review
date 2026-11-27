import type {AccountSessionBoundary} from '../constants/helpers';
import type {
  CoinCheckoutRecoveryBatch,
  CoinCheckoutResult,
} from './coinCheckoutTypes';
import {notifyWalletSettlement} from './walletSettlement';

type CoinCheckoutFlight = {
  intentKey: string;
  promise: Promise<CoinCheckoutResult>;
};

const checkoutFlights = new Map<string, CoinCheckoutFlight>();
const reconciliationFlights = new Map<
  string,
  Promise<CoinCheckoutRecoveryBatch | null>
>();
const emittedCredits = new Set<string>();
const MAX_EMITTED_CREDITS = 128;

export const runCoinCheckoutSingleFlight = (
  ownerKey: string,
  intentKey: string,
  operation: () => Promise<CoinCheckoutResult>,
) => {
  const current = checkoutFlights.get(ownerKey);
  if (current) {
    if (current.intentKey === intentKey) return current.promise;
    const error = new Error('Coin checkout already in progress') as Error & {
      code?: string;
    };
    error.code = 'coin_checkout_in_progress';
    return Promise.reject(error);
  }

  const reconciliation = reconciliationFlights.get(ownerKey);
  let flight: Promise<CoinCheckoutResult>;
  flight = (
    reconciliation
      ? reconciliation
          .catch(() => null)
          .then(
            recovered =>
              // This tap was made against the balance before recovery settled.
              // Deliver that credit before offering another explicit payment.
              recovered?.credits.at(-1) ?? operation(),
          )
      : operation()
  ).finally(() => {
    if (checkoutFlights.get(ownerKey)?.promise === flight) {
      checkoutFlights.delete(ownerKey);
    }
  });
  checkoutFlights.set(ownerKey, {intentKey, promise: flight});
  return flight;
};

export const runCoinCheckoutReconciliationSingleFlight = (
  ownerKey: string,
  operation: () => Promise<CoinCheckoutRecoveryBatch | null>,
) => {
  const current = reconciliationFlights.get(ownerKey);
  if (current) return current;
  const checkout = checkoutFlights.get(ownerKey);
  // A live checkout owns the payment surface. Once it reaches a terminal
  // result, the existing recovery pass can check any other saved attempts.
  // A pending result still uses the runtime's bounded retry delay.
  const reconciliation = checkout
    ? checkout.promise.then(result =>
        result.pending ? {credits: [], pending: true} : operation(),
      )
    : operation();
  const flight = reconciliation.finally(() => {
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
    emittedCredits.add(creditKey);
    addedCredit = true;
  }
  if (!addedCredit) return;
  while (emittedCredits.size > MAX_EMITTED_CREDITS) {
    const oldest = emittedCredits.values().next().value;
    if (typeof oldest !== 'string') break;
    emittedCredits.delete(oldest);
  }
  try {
    notifyWalletSettlement(boundary);
  } catch {
    // The account changed after settlement. Its balance is no longer shown.
  }
};
