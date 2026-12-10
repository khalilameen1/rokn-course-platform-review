import {LRUCache} from 'lru-cache';
import {captureAccountSessionBoundary} from './accountStorage';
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
  try {
    const boundary = await captureAccountSessionBoundary();
    if (boundary.scope !== accountScope || emittedCredits.has(receiptKey)) return;
    notifyWalletSettlement(boundary);
    emittedCredits.set(receiptKey, true);
  } catch {
    // Wallet delivery can retry after account storage or ownership changes.
  }
};
