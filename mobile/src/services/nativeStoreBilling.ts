import {
  getAvailablePurchases,
  initConnection,
  purchaseUpdatedListener,
  type Purchase,
} from 'expo-iap';
import {publicRequest} from '../constants/api';
import {
  assertAccountSessionBoundary,
  captureAccountSessionBoundary,
  type AccountSessionBoundary,
} from './accountStorage';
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
  boundary: AccountSessionBoundary;
  accountBinding: string;
};

let connectionPromise: Promise<void> | null = null;
let listenersReady = false;
const reconciliationFlights = new Map<string, Promise<{pending: boolean}>>();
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
      const boundary = await captureAccountSessionBoundary();
      if (boundary.scope.startsWith('guest-')) return null;
      const context = payload<StoreBillingContext>(
        await publicRequest.get('store-billing/context'),
      );
      assertAccountSessionBoundary(boundary);
      const accountBinding = contextBinding(context);
      return accountBinding ? {boundary, accountBinding} : null;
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
      owner.boundary,
    );
    void emitNativeStoreCreditOnce(
      nativePurchaseKey(purchase),
      result,
      owner.boundary.scope,
    );
  } catch (error: unknown) {
    if (receiptBelongsToAnotherAccount(error)) {
      // The receipt remains in the provider queue for its bound account.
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

const reconcileOutstandingPurchases = async () => {
  const owner = await currentStoreBillingOwner();
  if (!owner) return {pending: false};

  const {boundary} = owner;
  const flightKey = `${boundary.scope}:${boundary.epoch}`;
  const existing = reconciliationFlights.get(flightKey);
  if (existing) return existing;

  const operation = (async () => {
    const purchases = await getAvailablePurchases({
      alsoPublishToEventListenerIOS: false,
      onlyIncludeActiveItemsIOS: false,
    });
    assertAccountSessionBoundary(boundary);
    let pending = false;
    for (const purchase of purchases) {
      if (!purchaseBelongsTo(purchase, owner)) continue;
      if (purchase.purchaseState === 'pending') {
        pending = true;
        continue;
      }
      if (purchase.purchaseState !== 'purchased') continue;

      try {
        const result = await verifyAndFinishNativePurchase(purchase, boundary);
        void emitNativeStoreCreditOnce(
          nativePurchaseKey(purchase),
          result,
          boundary.scope,
        );
      } catch (error: unknown) {
        assertAccountSessionBoundary(boundary);
        // Continue through the queue and retry unresolved receipts for this account.
        if (!receiptBelongsToAnotherAccount(error)) pending = true;
        reportClientError(
          error instanceof Error
            ? error
            : new Error('native_store_reconciliation_failed'),
          {source: 'native_store_reconciliation'},
        );
      }
    }
    assertAccountSessionBoundary(boundary);
    return {pending};
  })();
  reconciliationFlights.set(flightKey, operation);
  try {
    return await operation;
  } finally {
    if (reconciliationFlights.get(flightKey) === operation) {
      reconciliationFlights.delete(flightKey);
    }
  }
};

export const reconcileNativeStorePurchases = async () => {
  await ensureConnection();
  return reconcileOutstandingPurchases();
};
