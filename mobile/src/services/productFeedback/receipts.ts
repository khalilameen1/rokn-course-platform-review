import AsyncStorage from '@react-native-async-storage/async-storage';
import {
  accountScopedStorageKey,
  assertAccountSessionBoundary,
  type AccountSessionBoundary,
} from '../accountStorage';
import {settleWithin} from '../../utils/settleWithin';
import {
  isRecord,
  isFeedbackPublicId,
  safeAccessToken,
  type ProductFeedbackReceipt,
} from './contracts';

import {
  RECEIPTS_KEY,
  readReceiptCredentials,
  writeReceiptCredentials,
  clearReceiptCredentials,
} from './receiptCredentials';

type StoredCaseReceipt = {
  accessToken?: string;
  publicId: string;
  updatedAt: number;
};

const receiptWrites = new Map<string, Promise<void>>();

const withReceiptWrite = <T>(
  key: string,
  operation: () => Promise<T>,
): Promise<T> => {
  const result = (receiptWrites.get(key) || Promise.resolve()).then(
    operation,
    operation,
  );
  const tail = result.then(
    () => undefined,
    () => undefined,
  );
  receiptWrites.set(key, tail);
  void tail.then(() => {
    if (receiptWrites.get(key) === tail) receiptWrites.delete(key);
  });
  return result;
};

const saveReceipts = async (
  key: string,
  next: StoredCaseReceipt[],
  previous: StoredCaseReceipt[],
) => {
  const tokens = (receipts: StoredCaseReceipt[]) =>
    Object.fromEntries(
      receipts.flatMap(r =>
        r.accessToken ? [[r.publicId, r.accessToken]] : [],
      ),
    );
  const retained = tokens(next);
  const prior = tokens(previous);
  // Keep the previous index usable until the new public metadata is durable.
  if (Object.keys(retained).length) {
    await writeReceiptCredentials(key, {...prior, ...retained});
  }
  await AsyncStorage.setItem(
    key,
    JSON.stringify(
      next.map(({accessToken, ...info}) =>
        accessToken ? {...info, hasAccessToken: true} : info,
      ),
    ),
  );
  if (Object.keys(prior).some(id => !(id in retained))) {
    await writeReceiptCredentials(key, retained);
  }
};

const loadStoredReceiptsFromKey = async (
  key: string,
  boundary?: AccountSessionBoundary,
  locked = false,
): Promise<StoredCaseReceipt[]> => {
  if (boundary) assertAccountSessionBoundary(boundary);
  const raw = await AsyncStorage.getItem(key);
  if (boundary) assertAccountSessionBoundary(boundary);
  if (!raw) return [];
  let parsed: unknown;
  try {
    parsed = JSON.parse(raw);
  } catch {
    return [];
  }
  if (!Array.isArray(parsed)) return [];
  const rows = parsed
    .filter(isRecord)
    .filter(row => isFeedbackPublicId(String(row.publicId || '').trim()))
    .slice(0, 20);
  const legacy = rows.some(row => safeAccessToken(row.accessToken));
  if (legacy && !locked) {
    // A newer receipt may have arrived since the first read. Migrate the
    // current snapshot under the same lock as saves, never the stale one.
    return withReceiptWrite(key, () =>
      loadStoredReceiptsFromKey(key, boundary, true),
    );
  }
  const stored = rows.some(row => row.hasAccessToken)
    ? await readReceiptCredentials(key)
    : {};
  const receipts = rows.map(row => ({
    publicId: String(row.publicId).trim(),
    updatedAt: Number(row.updatedAt) || 0,
    accessToken:
      safeAccessToken(row.accessToken) ||
      safeAccessToken(stored[String(row.publicId)]),
  }));
  if (boundary) assertAccountSessionBoundary(boundary);
  if (legacy) {
    await saveReceipts(key, receipts, []);
  }
  return receipts;
};

export const loadStoredReceipts = async (
  boundary: AccountSessionBoundary,
): Promise<StoredCaseReceipt[]> => {
  const key = await accountScopedStorageKey(RECEIPTS_KEY, boundary);
  return loadStoredReceiptsFromKey(key, boundary);
};

const rememberCaseReceipt = async (
  receipt: ProductFeedbackReceipt,
  boundary: AccountSessionBoundary,
) => {
  assertAccountSessionBoundary(boundary);
  const key = await accountScopedStorageKey(RECEIPTS_KEY, boundary);
  // Read and write through one resolved owner. Recomputing the key after an
  // account switch could otherwise merge the next learner's case ids into the
  // previous learner's receipt list.
  await withReceiptWrite(key, async () => {
    assertAccountSessionBoundary(boundary);
    const current = await loadStoredReceiptsFromKey(key, boundary, true);
    const next = [
      {
        publicId: receipt.publicId,
        accessToken: receipt.accessToken,
        updatedAt: Date.now(),
      },
      ...current.filter(item => item.publicId !== receipt.publicId),
    ].slice(0, 20);
    await saveReceipts(key, next, current);
    assertAccountSessionBoundary(boundary);
  });
};

export const persistProductFeedbackReceipt = async (
  receipt: ProductFeedbackReceipt,
  boundary: AccountSessionBoundary,
): Promise<boolean> => {
  assertAccountSessionBoundary(boundary);
  // Delivery is already confirmed. Keep late local writes ordered without
  // holding the received state hostage to native storage availability.
  const saved = await settleWithin(
    rememberCaseReceipt(receipt, boundary).then(() => true),
    false,
  );
  assertAccountSessionBoundary(boundary);
  return saved;
};

const scopedFeedbackKey = (base: string, scope: string) => `${base}:${scope}`;

/** Copies before removal; late native writes remain serialized per owner. */
export const copyGuestFeedbackReceipts = async (
  guestScope: string,
  accountScope: string,
  accountBoundary?: AccountSessionBoundary,
): Promise<{
  guestReceipts: StoredCaseReceipt[];
  receipts: StoredCaseReceipt[];
} | null> => {
  const guestReceiptsKey = scopedFeedbackKey(RECEIPTS_KEY, guestScope);
  const accountReceiptsKey = scopedFeedbackKey(RECEIPTS_KEY, accountScope);
  // A timed-out native write can still land. Do not declare migration complete
  // or remove the guest's original recovery draft ahead of that raw queue.
  const ready = await settleWithin(
    Promise.all([
      receiptWrites.get(guestReceiptsKey),
      receiptWrites.get(accountReceiptsKey),
    ]).then(() => true),
    false,
  );
  if (!ready) return null;
  if (accountBoundary) assertAccountSessionBoundary(accountBoundary);
  const copied = await settleWithin(
    withReceiptWrite(accountReceiptsKey, async () => {
      if (accountBoundary) assertAccountSessionBoundary(accountBoundary);
      const [guestReceipts, accountReceipts] = await Promise.all([
        withReceiptWrite(guestReceiptsKey, () =>
          loadStoredReceiptsFromKey(guestReceiptsKey, accountBoundary, true),
        ),
        loadStoredReceiptsFromKey(accountReceiptsKey, accountBoundary, true),
      ]);
      const merged = new Map<string, StoredCaseReceipt>();
      [...accountReceipts, ...guestReceipts]
        .sort((left, right) => left.updatedAt - right.updatedAt)
        .forEach(receipt => merged.set(receipt.publicId, receipt));
      const receipts = [...merged.values()]
        .sort((left, right) => right.updatedAt - left.updatedAt)
        .slice(0, 20);
      await saveReceipts(accountReceiptsKey, receipts, accountReceipts);
      if (accountBoundary) assertAccountSessionBoundary(accountBoundary);
      return {guestReceipts, receipts};
    }),
    null,
  );
  if (accountBoundary) assertAccountSessionBoundary(accountBoundary);
  return copied;
};

export const removeGuestFeedbackReceipts = async (
  guestScope: string,
  accountBoundary?: AccountSessionBoundary,
): Promise<boolean> => {
  const guestReceiptsKey = scopedFeedbackKey(RECEIPTS_KEY, guestScope);
  const removed = await settleWithin(
    withReceiptWrite(guestReceiptsKey, async () => {
      if (accountBoundary) assertAccountSessionBoundary(accountBoundary);
      await clearReceiptCredentials(guestReceiptsKey);
      await AsyncStorage.removeItem(guestReceiptsKey);
      return true;
    }),
    false,
  );
  if (accountBoundary) assertAccountSessionBoundary(accountBoundary);
  return removed;
};

/** Merge the claim result into the latest receipts, never a stale copy. */
export const markFeedbackReceiptsClaimed = async (
  accountScope: string,
  claimedIds: Set<string>,
  accountBoundary?: AccountSessionBoundary,
): Promise<boolean> => {
  const accountReceiptsKey = scopedFeedbackKey(RECEIPTS_KEY, accountScope);
  const tracked = await settleWithin(
    withReceiptWrite(accountReceiptsKey, async () => {
      const latest = await loadStoredReceiptsFromKey(
        accountReceiptsKey,
        accountBoundary,
        true,
      );
      await saveReceipts(
        accountReceiptsKey,
        latest.map(receipt =>
          claimedIds.has(receipt.publicId)
            ? {...receipt, accessToken: undefined}
            : receipt,
        ),
        latest,
      );
      return true;
    }),
    false,
  );
  if (accountBoundary) assertAccountSessionBoundary(accountBoundary);
  return tracked;
};
