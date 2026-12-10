import {STORE_RECONCILIATION_KEY} from './financialRecoveryKeys';
import {LRUCache} from 'lru-cache';
import {
  accountScopedStorageKey,
  captureAccountSessionBoundary,
  type AccountSessionBoundary,
} from './accountStorage';
import type {CoinCheckoutResult} from './coinCheckoutTypes';
import {notifyWalletSettlement} from './walletSettlement';

const MAX_EMITTED_CREDIT_KEYS = 128;
const emittedCredits = new LRUCache<string, true>({
  max: MAX_EMITTED_CREDIT_KEYS,
});

/** Best-effort UI delivery only; receipt verification and settlement live elsewhere.
 * A verified store credit is announced on the one wallet settlement channel. */
export const emitNativeStoreCreditOnce = async (
  receiptKey: string,
  result: CoinCheckoutResult,
  accountScope: string,
): Promise<void> => {
  if (!result.success || emittedCredits.has(receiptKey)) return;
  let boundary: AccountSessionBoundary;
  let currentScope: string;
  try {
    boundary = await captureAccountSessionBoundary();
    currentScope = await accountScopedStorageKey(
      STORE_RECONCILIATION_KEY,
      boundary,
    );
  } catch {
    // An unavailable local account key cannot turn an accepted payment into a
    // rejection. Do not consume the notification key; recovery may retry it.
    return;
  }
  if (currentScope !== accountScope || emittedCredits.has(receiptKey)) return;
  emittedCredits.set(receiptKey, true);
  try {
    notifyWalletSettlement(boundary);
  } catch {
    // The account changed after verification. Its balance is no longer shown.
  }
};
