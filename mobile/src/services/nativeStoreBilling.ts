import {STORE_RECONCILIATION_KEY} from './financialRecoveryKeys';
import {
  getAvailablePurchases,
  initConnection,
  purchaseUpdatedListener,
  type Purchase,
} from 'expo-iap';
import {publicRequest} from '../constants/api';
import {accountScopedStorageKey} from './accountStorage';
import {
  IS_APP_STORE_DISTRIBUTION,
  IS_PLAY_DISTRIBUTION,
} from '../constants/distribution';
import {payload} from './api/responseDecoding';
import {reportClientError} from './operationalTelemetry';
import {errorCode} from '../utils/errorPayload';
import {emitNativeStoreCreditOnce} from './nativeStoreCredits';
import {
  nativePurchaseKey,
  verifyAndFinishNativePurchase,
} from './nativeStoreReceipt';

type StoreBillingContext = {
  google_obfuscated_account_id?: unknown;
  apple_app_account_token?: unknown;
};

type StoreBillingOwner = {
  accountScope: string;
  accountBinding: string;
};

let connectionPromise: Promise<void> | null = null;
let listenersReady = false;
const reconciliationFlights = new Map<
  string,
  Promise<{pending: boolean; pendingProductIds: string[]; reconciled: number}>
>();
const normalizedBinding = (value: unknown) =>
  String(value || '')
    .trim()
    .toLowerCase();

const contextBinding = (context: StoreBillingContext) =>
  normalizedBinding(
    IS_PLAY_DISTRIBUTION
      ? context.google_obfuscated_account_id
      : context.apple_app_account_token,
  );

const purchaseBinding = (purchase: Purchase) =>
  normalizedBinding(
    IS_PLAY_DISTRIBUTION && 'obfuscatedAccountIdAndroid' in purchase
      ? purchase.obfuscatedAccountIdAndroid
      : IS_APP_STORE_DISTRIBUTION && 'appAccountToken' in purchase
      ? purchase.appAccountToken
      : '',
  );

const currentStoreBillingOwner =
  async (): Promise<StoreBillingOwner | null> => {
    try {
      const accountScope = await accountScopedStorageKey(
        STORE_RECONCILIATION_KEY,
      );
      const context = payload<StoreBillingContext>(
        await publicRequest.get('store-billing/context'),
      );
      const accountBinding = contextBinding(context);
      const confirmedAccountScope = await accountScopedStorageKey(
        STORE_RECONCILIATION_KEY,
      );
      return accountBinding && confirmedAccountScope === accountScope
        ? {accountScope, accountBinding}
        : null;
    } catch {
      // Guests and interrupted sessions do not own an authenticated store
      // receipt. Leave it in the provider queue for its bound Rokn account.
      return null;
    }
  };

const purchaseBelongsTo = (purchase: Purchase, owner: StoreBillingOwner) => {
  const receiptBinding = purchaseBinding(purchase);
  if (receiptBinding) return receiptBinding === owner.accountBinding;

  // Some bridges omit the account binding after a process restart even though
  // it remains signed inside the provider receipt. Let the backend inspect an
  // unbound callback: provider verification is authoritative and enforces the
  // Rokn account binding before a single coin is credited.
  return true;
};

const receiptBelongsToAnotherAccount = (error: unknown) =>
  ['store_account_mismatch', 'store_purchase_already_claimed'].includes(
    errorCode(error).trim().toLowerCase(),
  );

const handlePurchaseUpdate = async (purchase: Purchase) => {
  if (purchase.purchaseState !== 'purchased') return;
  const owner = await currentStoreBillingOwner();
  if (!owner || !purchaseBelongsTo(purchase, owner)) return;
  try {
    const result = await verifyAndFinishNativePurchase(
      purchase,
      owner.accountScope,
    );
    void emitNativeStoreCreditOnce(
      nativePurchaseKey(purchase),
      result,
      owner.accountScope,
    );
  } catch (error: unknown) {
    if (receiptBelongsToAnotherAccount(error)) {
      // An unbound callback from a previous Rokn account can be published by
      // the store while this account has its own sheet open. The backend has
      // rejected its owner authoritatively; it must not reject the new
      // account's unrelated active purchase.
      return;
    }
    reportClientError(
      error instanceof Error
        ? error
        : new Error('native_store_verification_failed'),
      {source: 'native_store_billing'},
    );
  }
};

const installListeners = () => {
  if (listenersReady) return;
  purchaseUpdatedListener(purchase => { void handlePurchaseUpdate(purchase); });
  listenersReady = true;
};

const ensureConnection = async () => {
  if (!IS_PLAY_DISTRIBUTION && !IS_APP_STORE_DISTRIBUTION) {
    throw new Error('NATIVE_STORE_UNAVAILABLE_FOR_DISTRIBUTION');
  }
  if (!connectionPromise) {
    connectionPromise = (async () => {
      const connected = await initConnection();
      if (!connected) throw new Error('STORE_CONNECTION_UNAVAILABLE');
      installListeners();
    })().catch(error => {
      connectionPromise = null;
      throw error;
    });
  }
  await connectionPromise;
};

const reconcileOutstandingPurchases = async (
  suppliedOwner?: StoreBillingOwner | null,
) => {
  const owner = suppliedOwner ?? (await currentStoreBillingOwner());
  if (!owner) {
    return {pending: false, pendingProductIds: [], reconciled: 0};
  }
  const existing = reconciliationFlights.get(owner.accountScope);
  if (existing) return existing;

  const operation = (async () => {
    const purchases = await getAvailablePurchases({
      alsoPublishToEventListenerIOS: false,
      onlyIncludeActiveItemsIOS: false,
    });
    const pendingProductIds = new Set<string>();
    let reconciled = 0;
    for (const purchase of purchases) {
      if (!purchaseBelongsTo(purchase, owner)) continue;
      if (purchase.purchaseState === 'pending') {
        pendingProductIds.add(purchase.productId);
        continue;
      }
      if (purchase.purchaseState !== 'purchased') continue;

      try {
        const result = await verifyAndFinishNativePurchase(
          purchase,
          owner.accountScope,
        );
        void emitNativeStoreCreditOnce(
          nativePurchaseKey(purchase),
          result,
          owner.accountScope,
        );
        reconciled += result.success ? 1 : 0;
      } catch (error: unknown) {
        // One unresolved receipt must not hide later receipts in the queue.
        // A receipt authoritatively bound to another Rokn account must not
        // block this learner from buying the same SKU. Other failures remain
        // pending because ignoring those could lose a genuinely paid receipt.
        if (!receiptBelongsToAnotherAccount(error)) {
          pendingProductIds.add(purchase.productId);
        }
        reportClientError(
          error instanceof Error
            ? error
            : new Error('native_store_reconciliation_failed'),
          {source: 'native_store_reconciliation'},
        );
      }
    }
    return {
      pending: pendingProductIds.size > 0,
      pendingProductIds: [...pendingProductIds],
      reconciled,
    };
  })();
  reconciliationFlights.set(owner.accountScope, operation);
  try {
    return await operation;
  } finally {
    if (reconciliationFlights.get(owner.accountScope) === operation) {
      reconciliationFlights.delete(owner.accountScope);
    }
  }
};

export const reconcileNativeStorePurchases = async () => {
  await ensureConnection();
  return reconcileOutstandingPurchases();
};
